(function () {
  // WordPress REST errors should be JSON, but PHP fatals, proxy errors and
  // empty responses can otherwise surface as the unhelpful JSON parse error.
  const readJsonResponse = async (response, action) => {
    const raw = await response.text();
    if (!raw.trim()) {
      throw new Error(action + ': the server returned an empty response (HTTP ' + response.status + '). Please check the WordPress REST API and PHP error log.');
    }
    try {
      return JSON.parse(raw);
    } catch (error) {
      const preview = raw.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 180);
      throw new Error(action + ': the server returned an invalid response (HTTP ' + response.status + '). ' + (preview || 'Please check the WordPress REST API and PHP error log.'));
    }
  };
  const money = value => new Intl.NumberFormat('en-NG', { maximumFractionDigits: 0 }).format(Math.max(0, Number(value) || 0));
  const formatDate = value => {
    if (!value) return '--';
    const date = new Date(value + 'T12:00:00');
    return Number.isNaN(date.getTime()) ? '--' : date.toLocaleDateString('en-NG', { day: 'numeric', month: 'short', year: 'numeric' });
  };
  const formatSummaryDate = value => {
    if (!value) return '--';
    const date = new Date(value + 'T12:00:00');
    return Number.isNaN(date.getTime()) ? '--' : date.toLocaleDateString('en-US', { weekday:'short', month:'short', day:'2-digit', year:'2-digit' });
  };
  const formatTime = value => {
    if (!value) return '';
    const parts = value.split(':').map(Number);
    const date = new Date(); date.setHours(parts[0] || 0, parts[1] || 0, 0, 0);
    return date.toLocaleTimeString('en-US', { hour:'numeric', minute:'2-digit', hour12:true });
  };
  const addMonths = (date, months) => {
    const d = new Date(date.getTime());
    const day = d.getDate();
    d.setDate(1);
    d.setMonth(d.getMonth() + months);
    const lastDay = new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate();
    d.setDate(Math.min(day, lastDay));
    return d;
  };
  const iso = date => [date.getFullYear(), String(date.getMonth() + 1).padStart(2, '0'), String(date.getDate()).padStart(2, '0')].join('-');
  // Use selected calendar units, not approximate 30-day months.
  const bookingUnits = (period, duration) => {
    return Math.max(1, Math.min(12, Number.parseInt(duration || '1', 10) || 1));
  };

  function initBookingForm(form) {
    if (form.dataset.nestaReady === '1') return;
    form.dataset.nestaReady = '1';
    const plan = form.querySelector('[name="period"]');
    const start = form.querySelector('[name="start_date"]');
    const end = form.querySelector('[name="end_date"]');
    const startTime = form.querySelector('[name="start_time"]');
    const endTime = form.querySelector('[name="end_time"]');
    const durationInput = form.querySelector('[name="duration"]');
    const durationField = form.querySelector('.nesta-duration-field');
    const durationLabel = form.querySelector('.nesta-duration-unit');
    const hourFields = form.querySelector('.nesta-hour-fields');
    const couponInput = form.querySelector('[name="coupon_code"]');
    const couponButton = form.querySelector('.nesta-coupon-apply');
    const couponMessage = form.querySelector('.nesta-coupon-message');
    const message = form.querySelector('.nesta-booking-message');
    const availabilityMessage = form.querySelector('.nesta-availability-message');
    const businessOpen = form.dataset.businessOpen || (window.NestaWSB && NestaWSB.businessOpen) || '08:00';
    const businessClose = form.dataset.businessClose || (window.NestaWSB && NestaWSB.businessClose) || '18:00';
    let selectedDateAvailable = null;
    const submit = form.querySelector('button[type="submit"]');
    const modal = form.closest('.nesta-booking-modal');
    const checkoutModal = form.querySelector('.nesta-checkout-modal');
    const receiptModal = checkoutModal;
    const receiptPanel = checkoutModal ? checkoutModal.querySelector('.nesta-receipt') : null;
    if (receiptModal && receiptModal.dataset.closeBound !== '1') {
      receiptModal.dataset.closeBound = '1';
      const closeReceipt = () => {
        receiptModal.hidden = true;
        receiptModal.setAttribute('aria-hidden', 'true');
        receiptModal.classList.remove('is-processing', 'is-receipt');
        document.body.classList.remove('nesta-checkout-open', 'nesta-receipt-open');
      };
      const closeButton = receiptModal.querySelector('.nesta-receipt-close');
      if (closeButton) closeButton.addEventListener('click', closeReceipt);
      document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && !receiptModal.hidden && receiptModal.classList.contains('is-receipt')) closeReceipt();
      });
    }
    let unitPrice = 0;
    let discount = 0;
    let appliedCoupon = '';
    let pendingPaymentReference = '';
    let pendingAccessCode = '';
    let pendingPaymentGateway = '';
    let paymentPolling = false;

    const summary = (selector, value) => { const node = form.querySelector(selector); if (node) node.textContent = value; };
    const calculate = () => {
      const period = plan ? plan.value : '';
      const selected = plan ? (plan.options[plan.selectedIndex] || null) : null;
      unitPrice = selected ? Number(selected.dataset.price || 0) : 0;
      const isHour = period === 'hour';
      if (hourFields) hourFields.hidden = !isHour;
      if (durationField) durationField.hidden = false;
      if (startTime) { startTime.required = isHour; startTime.min = businessOpen; startTime.max = businessClose; }
      if (endTime) { endTime.required = isHour; endTime.readOnly = isHour; endTime.min = businessOpen; endTime.max = businessClose; }
      if (durationInput) { durationInput.required = !!period; durationInput.disabled = false; durationInput.min = '1'; durationInput.max = '12'; durationInput.step = '1'; durationInput.placeholder = 'e.g. 1'; }
      const selectedDuration = bookingUnits(period, durationInput ? durationInput.value : 1);
      const durationUnit = isHour ? 'hour' : (period === 'week' ? 'week' : (period === 'month' ? 'month' : 'day'));
      if (durationLabel) durationLabel.textContent = period ? (durationUnit + (selectedDuration === 1 ? '' : 's')) : 'Select a plan';
      summary('[data-summary-duration]', selectedDuration + ' ' + durationUnit + (selectedDuration === 1 ? '' : 's'));
      if (isHour && startTime && endTime && startTime.value) {
        const [hours, minutes] = startTime.value.split(':').map(Number);
        const totalMinutes = (hours * 60) + minutes + (selectedDuration * 60);
        const calculatedEnd = String(Math.floor(totalMinutes / 60)).padStart(2,'0') + ':' + String(totalMinutes % 60).padStart(2,'0');
        endTime.value = (startTime.value >= businessOpen && startTime.value < businessClose && calculatedEnd <= businessClose && totalMinutes < 24 * 60) ? calculatedEnd : '';
      }
      // Show the selected plan's price immediately, even before a date is chosen.
      // Date/time selection controls booking validity, not whether the customer can see the price.
      let units = period ? selectedDuration : 0;
      // An hourly plan displays its per-hour price immediately; time selection validates the booking, not price visibility.
      const subtotal = unitPrice * Math.max(0, units);
      discount = Math.min(discount, subtotal);
      summary('[data-summary-plan]', selected && selected.value ? selected.textContent.split('—')[0].trim() : 'Please select a plan');
      const startDateLabel = formatSummaryDate(start && start.value);
      const endDateLabel = formatSummaryDate(end && end.value);
      const operatingHours = form.dataset.operatingHours || (businessOpen + ' – ' + businessClose);
      if (period === 'hour') {
        summary('[data-summary-start]', startDateLabel + (startTime && startTime.value ? ' - ' + formatTime(startTime.value) : ''));
        summary('[data-summary-end]', endDateLabel + (endTime && endTime.value ? ' - ' + formatTime(endTime.value) : ''));
      } else if (period === 'day') {
        summary('[data-summary-start]', startDateLabel + (startDateLabel !== '--' ? ' · ' + operatingHours : ''));
        summary('[data-summary-end]', endDateLabel + (endDateLabel !== '--' ? ' · ' + operatingHours : ''));
      } else {
        summary('[data-summary-start]', startDateLabel);
        summary('[data-summary-end]', endDateLabel);
      }
      summary('[data-summary-total]', '₦' + money(subtotal - discount));
      summary('[data-summary-discount]', '−₦' + money(discount));
      const discountRow = form.querySelector('.nesta-discount-row');
      if (discountRow) discountRow.hidden = !discount;
      form.dataset.subtotal = String(subtotal);
      form.dataset.total = String(Math.max(0, subtotal - discount));
      if (appliedCoupon && couponInput && couponInput.value.trim().toUpperCase() !== appliedCoupon) clearCoupon();
    };

    const defaultEndDate = () => {
      if (!start || !start.value || !plan || !plan.value || !end) return;
      const base = new Date(start.value + 'T12:00:00');
      const count = Math.max(1, Math.min(12, Number(durationInput && durationInput.value || 1)));
      if (plan.value === 'hour' || plan.value === 'day') {
        base.setDate(base.getDate() + (plan.value === 'day' ? count - 1 : 0));
        end.value = iso(base);
      } else if (plan.value === 'week') {
        base.setDate(base.getDate() + (count * 7) - 1);
        end.value = iso(base);
      } else if (plan.value === 'month') {
        const next = addMonths(base, count);
        next.setDate(next.getDate() - 1);
        end.value = iso(next);
      }
      calculate();
    };

    const checkDateAvailability = async () => {
      if (!start || !start.value) { selectedDateAvailable = null; return true; }
      if (availabilityMessage) availabilityMessage.textContent = 'Checking date availability…';
      try {
        const url = NestaWSB.restUrl + 'availability?package_id=' + encodeURIComponent(form.dataset.package) + '&date=' + encodeURIComponent(start.value);
        const response = await fetch(url); const result = await readJsonResponse(response, 'Availability check');
        if (!response.ok) throw new Error(result.message || 'Could not check availability.');
        selectedDateAvailable = !!result.available;
        if (availabilityMessage) { availabilityMessage.textContent = result.available ? 'This start date is available.' : (result.reason || result.holiday || 'This date is unavailable.'); availabilityMessage.classList.toggle('is-error', !result.available); availabilityMessage.classList.toggle('is-success', !!result.available); }
        return !!result.available;
      } catch (error) { selectedDateAvailable = null; if (availabilityMessage) availabilityMessage.textContent = 'Availability will be confirmed before reservation.'; return true; }
    };

    const calendar = form.querySelector('[data-calendar]');
    const calendarMonth = calendar && calendar.querySelector('[data-calendar-month]');
    const calendarDays = calendar && calendar.querySelector('[data-calendar-days]');
    const calendarPrev = calendar && calendar.querySelector('[data-calendar-prev]');
    const calendarNext = calendar && calendar.querySelector('[data-calendar-next]');
    const calendarToggle = form.querySelector('[data-calendar-toggle]');
    const calendarSelectedLabel = form.querySelector('[data-calendar-selected-label]');
    const updateCalendarSelectedLabel = () => { if (calendarSelectedLabel) calendarSelectedLabel.textContent = start && start.value ? formatSummaryDate(start.value) : 'Select an available date'; };
    updateCalendarSelectedLabel();
    if (calendar && calendarToggle) {
      calendar.hidden = true;
      calendarToggle.setAttribute('aria-expanded','false');
      calendarToggle.addEventListener('click', () => {
        const opening = calendar.hidden;
        calendar.hidden = !opening;
        calendarToggle.setAttribute('aria-expanded', opening ? 'true' : 'false');
        if (opening) { renderCalendar(); const selectedDay = calendarDays && calendarDays.querySelector('.is-selected'); if (selectedDay) selectedDay.focus(); }
      });
    }
    let visibleMonth = start && start.value ? new Date(start.value + 'T12:00:00') : (start && start.min ? new Date(start.min + 'T12:00:00') : new Date());
    visibleMonth = new Date(visibleMonth.getFullYear(), visibleMonth.getMonth(), 1);
    let monthAvailability = {};
    const renderCalendar = async () => {
      if (!calendar || !calendarDays || !calendarMonth) return;
      const monthKey = visibleMonth.getFullYear() + '-' + String(visibleMonth.getMonth()+1).padStart(2,'0');
      calendarMonth.textContent = visibleMonth.toLocaleDateString('en-US',{month:'long',year:'numeric'});
      const minimumDate = start && start.min ? start.min : iso(new Date());
      if (calendarPrev) calendarPrev.disabled = monthKey <= minimumDate.slice(0,7);
      calendarDays.innerHTML = '<span class="nesta-calendar-loading">Checking availability…</span>';
      try {
        const query = new URLSearchParams({package_id:form.dataset.package,month:monthKey,period:plan ? plan.value : 'day',duration:durationInput ? durationInput.value : '1'});
        const response = await fetch(NestaWSB.restUrl + 'availability/month?' + query.toString());
        const result = await readJsonResponse(response,'Calendar availability');
        if (!response.ok) throw new Error(result.message || 'Could not load availability.');
        monthAvailability = {};
        (result.days || []).forEach(item => { monthAvailability[item.date] = item; });
      } catch (error) {
        monthAvailability = {};
        calendarDays.innerHTML = '<span class="nesta-calendar-loading">Availability could not be loaded. Please refresh and try again.</span>';
        if (availabilityMessage) availabilityMessage.textContent = 'Calendar availability is temporarily unavailable.';
        return;
      }
      const firstWeekday = new Date(visibleMonth.getFullYear(),visibleMonth.getMonth(),1).getDay();
      const daysInMonth = new Date(visibleMonth.getFullYear(),visibleMonth.getMonth()+1,0).getDate();
      const todayKey = start && start.min ? start.min : iso(new Date());
      let html = '';
      for (let blank=0; blank<firstWeekday; blank++) html += '<span class="nesta-calendar-empty" aria-hidden="true"></span>';
      for (let day=1; day<=daysInMonth; day++) {
        const date = iso(new Date(visibleMonth.getFullYear(),visibleMonth.getMonth(),day));
        const status = monthAvailability[date];
        const past = date < todayKey;
        const available = status ? !!status.available : !past;
        const disabled = past || !available;
        const selected = start && start.value === date;
        const title = status && status.reason ? status.reason : (available ? 'Available' : 'Unavailable');
        html += '<button type="button" class="nesta-calendar-day'+(available?' is-available':' is-unavailable')+(selected?' is-selected':'')+'" data-calendar-date="'+date+'" title="'+title.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;')+'" '+(disabled?'disabled':'')+' aria-pressed="'+(selected?'true':'false')+'">'+day+'</button>';
      }
      calendarDays.innerHTML = html;
      if (calendarPrev) calendarPrev.disabled = monthKey <= todayKey.slice(0,7);
    };
    if (calendarDays && calendarDays.dataset.bound !== '1') {
      calendarDays.dataset.bound = '1';
      calendarDays.addEventListener('click', event => {
        const button = event.target.closest('[data-calendar-date]');
        if (!button || button.disabled || !start) return;
        start.value = button.dataset.calendarDate;
        updateCalendarSelectedLabel();
        if (calendar) calendar.hidden = true;
        if (calendarToggle) calendarToggle.setAttribute('aria-expanded','false');
        start.dispatchEvent(new Event('change',{bubbles:true}));
      });
    }
    if (calendarPrev) calendarPrev.addEventListener('click', () => { visibleMonth = new Date(visibleMonth.getFullYear(),visibleMonth.getMonth()-1,1); renderCalendar(); });
    if (calendarNext) calendarNext.addEventListener('click', () => { visibleMonth = new Date(visibleMonth.getFullYear(),visibleMonth.getMonth()+1,1); renderCalendar(); });
    renderCalendar();

    const clearCoupon = () => {
      discount = 0; appliedCoupon = '';
      if (couponMessage) { couponMessage.textContent = ''; couponMessage.className = 'nesta-coupon-message'; }
      calculate();
    };

    if (plan) { const onPlanChange = () => { clearCoupon(); defaultEndDate(); calculate(); renderCalendar(); }; plan.addEventListener('change', onPlanChange); plan.addEventListener('input', onPlanChange); }
    calculate();
    if (start) {
      const onStartDateChange = () => {
        updateCalendarSelectedLabel();
        if (start.value) visibleMonth = new Date(start.value + 'T12:00:00');
        visibleMonth = new Date(visibleMonth.getFullYear(), visibleMonth.getMonth(), 1);
        clearCoupon();
        defaultEndDate();
        calculate();
        checkDateAvailability();
        renderCalendar();
      };
      start.addEventListener('change', onStartDateChange);
      start.addEventListener('input', onStartDateChange);
      // Some mobile date pickers dispatch change late; blur is a reliable
      // additional synchronization point and is harmless on desktop.
      start.addEventListener('blur', onStartDateChange);
    }
    if (durationInput) {
      const onDurationChange = () => { clearCoupon(); defaultEndDate(); calculate(); renderCalendar(); };
      durationInput.addEventListener('input', onDurationChange);
      durationInput.addEventListener('change', onDurationChange);
    }
    if (end) end.addEventListener('change', () => { clearCoupon(); calculate(); });
    if (startTime) { const onStartTimeChange = () => { clearCoupon(); calculate(); if (plan && plan.value === 'hour' && startTime.value && (!endTime || !endTime.value) && availabilityMessage) { availabilityMessage.textContent = 'This booking must finish by ' + businessClose + '. Choose an earlier start time or a shorter duration.'; availabilityMessage.classList.add('is-error'); } else if (availabilityMessage) availabilityMessage.classList.remove('is-error'); }; startTime.addEventListener('change', onStartTimeChange); startTime.addEventListener('input', onStartTimeChange); }

    document.querySelectorAll('.nesta-package-page-shell .nesta-plan-option').forEach(button => {
      if (button.dataset.nestaPlanBound === '1') return;
      button.dataset.nestaPlanBound = '1';
      button.addEventListener('click', () => {
        if (!plan) return;
        plan.value = button.dataset.period;
        plan.dispatchEvent(new Event('change', { bubbles: true }));
        document.querySelectorAll('.nesta-package-page-shell .nesta-plan-option').forEach(item => item.classList.toggle('is-selected', item === button));
      });
    });

    const openCheckout = form.querySelector('.nesta-open-checkout');
    const setCheckoutOpen = isOpen => {
      if (!checkoutModal) return;
      checkoutModal.hidden = !isOpen;
      checkoutModal.setAttribute('aria-hidden', isOpen ? 'false' : 'true');
      document.body.classList.toggle('nesta-checkout-open', isOpen);
    };
    const reopenCheckoutForRetry = text => {
      hidePaymentProcessing();
      if (receiptPanel) receiptPanel.hidden = true;
      if (checkoutModal) checkoutModal.classList.remove('is-receipt');
      setCheckoutOpen(true);
      const feedbackText = text || 'Your booking is still awaiting payment. You can try again or check the payment status.';
      const pendingFeedback = /still being confirmed|check the same transaction|awaiting confirmation|still processing|not confirmed yet/i.test(feedbackText);
      form.querySelectorAll('.nesta-booking-message').forEach(node => {
        node.textContent = feedbackText;
        node.classList.remove('is-error','is-pending','is-success');
        node.classList.add(pendingFeedback ? 'is-pending' : 'is-error');
      });
      const payButton = form.querySelector('.nesta-pay-submit');
      if (payButton) { payButton.disabled = false; payButton.textContent = pendingPaymentReference ? 'Check payment status' : 'Try payment again'; }
    };
    if (openCheckout && checkoutModal) {
      openCheckout.addEventListener('click', () => {
        if (!plan || !plan.value) { if (message) message.textContent = 'Please select a plan.'; return; }
        if (!start || !start.value) { if (message) message.textContent = 'Please select your booking date.'; const firstAvailableDate = calendarDays && calendarDays.querySelector('[data-calendar-date]:not(:disabled)'); if (firstAvailableDate) firstAvailableDate.focus(); return; }
        // Always derive the end date immediately before opening checkout. Do not
        // depend on a browser-specific date-input event having fired first.
        defaultEndDate();
        if (!end || !end.value) { if (message) message.textContent = 'We could not calculate the end date. Please reselect your start date.'; return; }
        if (plan.value === 'hour' && (!startTime || !startTime.value || !endTime || !endTime.value || startTime.value < businessOpen || endTime.value > businessClose)) {
          if (message) message.textContent = 'Choose a start time and duration that finish between ' + businessOpen + ' and ' + businessClose + '.';
          if (startTime) startTime.focus();
          return;
        }
        const customerFields = form.querySelector('.nesta-customer-checkout-fields');
        if (customerFields) customerFields.querySelectorAll('[data-checkout-required]').forEach(field => { field.required = true; });
        checkoutModal.classList.remove('is-processing');
        setCheckoutOpen(true);
        if (message) message.textContent = '';
        const first = checkoutModal.querySelector('input,select');
        if (first) first.focus();
      });
      checkoutModal.querySelectorAll('[data-checkout-close]').forEach(node => node.addEventListener('click', () => {
        setCheckoutOpen(false);
      }));
    }

    if (couponInput) couponInput.addEventListener('input', () => { if (appliedCoupon && couponInput.value.trim().toUpperCase() !== appliedCoupon) clearCoupon(); });

    if (couponButton) couponButton.addEventListener('click', async () => {
      const code = couponInput ? couponInput.value.trim().toUpperCase() : '';
      const subtotal = Number(form.dataset.subtotal || 0);
      if (!code) { if (couponMessage) couponMessage.textContent = 'Enter a coupon code first.'; return; }
      if (!subtotal) { if (couponMessage) couponMessage.textContent = 'Select an available plan before applying a coupon.'; return; }
      couponButton.disabled = true; couponButton.textContent = 'Checking…';
      try {
        const response = await fetch(NestaWSB.restUrl + 'coupons/validate', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ code, subtotal }) });
        const result = await readJsonResponse(response, 'Coupon validation');
        if (!response.ok) throw new Error(result.message || 'Coupon could not be applied.');
        discount = Number(result.discount || 0); appliedCoupon = code;
        if (couponMessage) { couponMessage.textContent = result.message || 'Coupon applied.'; couponMessage.className = 'nesta-coupon-message is-success'; }
        calculate();
      } catch (error) {
        discount = 0; appliedCoupon = '';
        if (couponMessage) { couponMessage.textContent = error.message; couponMessage.className = 'nesta-coupon-message is-error'; }
        calculate();
      } finally { couponButton.disabled = false; couponButton.textContent = 'Apply'; }
    });

    const showPaymentProcessing = (messageText) => {
      if (!receiptModal) {
        if (message) message.textContent = messageText || 'Payment received. Confirming your booking…';
        return;
      }
      const progress = receiptModal.querySelector('.nesta-payment-processing');
      if (progress) {
        const status = progress.querySelector('.nesta-processing-message');
        if (status && messageText) status.textContent = messageText;
        progress.hidden = false;
      }
      if (receiptPanel) receiptPanel.hidden = true;
      checkoutModal.classList.remove('is-receipt');
      checkoutModal.classList.add('is-processing');
      setCheckoutOpen(true);
      const close = receiptModal.querySelector('.nesta-receipt-close');
      if (close) close.hidden = true;
    };

    const hidePaymentProcessing = () => {
      if (!receiptModal) return;
      const progress = receiptModal.querySelector('.nesta-payment-processing');
      if (progress) progress.hidden = true;
      checkoutModal.classList.remove('is-processing');
      const close = receiptModal.querySelector('.nesta-receipt-close');
      if (close) close.hidden = false;
    };

    const renderReceipt = receipt => {
      if (!receiptPanel || !receipt) return;
      hidePaymentProcessing();
      const detailBox = receiptPanel.querySelector('.nesta-receipt-details');
      if (detailBox) {
        detailBox.innerHTML = '';
        const list = document.createElement('dl');
        const items = [
          ['Reference', receipt.reference],
          ['Customer', receipt.customer_name],
          ['Email', receipt.customer_email],
          ['Space', receipt.package],
          ['Plan', receipt.plan],
          ['Duration', receipt.duration_label || (receipt.duration + ' ' + (receipt.duration === 1 ? 'unit' : 'units'))],
          ['Start date', receipt.start_display || formatDate(receipt.start_date)],
          ['End date', receipt.end_display || formatDate(receipt.end_date)],
          ['Payment method', receipt.gateway],
          ['Amount paid', '₦' + receipt.amount]
        ];
        items.forEach(([label, value]) => {
          const row = document.createElement('div');
          const term = document.createElement('dt');
          const description = document.createElement('dd');
          term.textContent = label;
          description.textContent = value || '—';
          row.append(term, description);
          list.appendChild(row);
        });
        detailBox.appendChild(list);
      }
      const download = receiptPanel.querySelector('.nesta-download-receipt');
      if (download) download.dataset.reference = receipt.reference;
      hidePaymentProcessing();
      checkoutModal.classList.remove('is-processing');
      checkoutModal.classList.add('is-receipt');
      receiptPanel.hidden = false;
      setCheckoutOpen(true);
      if (message) message.textContent = '';
      const panel = checkoutModal.querySelector('.nesta-checkout-panel');
      if (panel) panel.scrollTop = 0;
    };

    const downloadButton = receiptPanel && receiptPanel.querySelector('.nesta-download-receipt');
    if (downloadButton && downloadButton.dataset.bound !== '1') {
      downloadButton.dataset.bound = '1';
      downloadButton.addEventListener('click', async () => {
        const reference = downloadButton.dataset.reference;
        if (!reference) return;
        downloadButton.disabled = true;
        downloadButton.textContent = 'Preparing PDF…';
        try {
          const response = await fetch(NestaWSB.restUrl + 'receipts/' + encodeURIComponent(reference), { headers: { 'Accept': 'application/json' }, cache: 'no-store' });
          const result = await readJsonResponse(response, 'Receipt download');
          if (!response.ok || !result.content) throw new Error(result.message || 'Could not prepare the receipt.');
          const binary = atob(result.content);
          const bytes = new Uint8Array(binary.length);
          for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
          const pdfBlob = new Blob([bytes], { type: 'application/pdf' });
          const url = URL.createObjectURL(pdfBlob);
          const anchor = document.createElement('a');
          anchor.href = url;
          anchor.download = result.filename || 'nesta-booking-receipt.pdf';
          document.body.appendChild(anchor);
          anchor.click();
          anchor.remove();
          window.setTimeout(() => URL.revokeObjectURL(url), 1500);
        } catch (error) {
          if (message) message.textContent = error.message;
        } finally {
          downloadButton.disabled = false;
          downloadButton.textContent = 'Download receipt (PDF)';
        }
      });
    }

    const verifyPayment = async reference => {
      const response = await fetch(NestaWSB.restUrl + 'payments/verify', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ reference })
      });
      const result = await readJsonResponse(response, 'Payment verification');
      if (response.ok && result.success && result.receipt) {
        renderReceipt(result.receipt);
        return true;
      }
      if (result.code === 'payment_pending') return false;
      const verificationError = new Error(result.message || 'Payment verification could not be completed.');
      verificationError.code = result.code || '';
      throw verificationError;
    };

    const pollPayment = async (reference, attempt) => {
      if (attempt === 0) { if (paymentPolling) return; paymentPolling = true; showPaymentProcessing('Your payment was received. We are confirming it securely with the payment provider. Please do not close this window or make another payment.'); }
      if (attempt >= 24) {
        paymentPolling = false;
        reopenCheckoutForRetry('Payment is still being confirmed. You can check the same transaction again. Please do not create another booking if your bank has already debited you.');
        return;
      }
      try {
        const complete = await verifyPayment(reference);
        if (complete) { paymentPolling = false; return; }
      } catch (error) {
        paymentPolling = false;
        if (error.code === 'payment_failed') { pendingPaymentReference = ''; pendingPaymentGateway = ''; pendingAccessCode = ''; }
        reopenCheckoutForRetry(error.message);
        return;
      }
      if (attempt === 2 || attempt === 6) showPaymentProcessing('Payment confirmation is still pending with the payment provider. Your payment is not being charged again.');
      window.setTimeout(() => pollPayment(reference, attempt + 1), 1500);
    };

    form.addEventListener('submit', async event => {
      event.preventDefault();
      if (pendingPaymentReference) {
        submit.disabled = true;
        submit.textContent = 'Checking payment…';
        showPaymentProcessing('Checking your payment securely. Please wait; you will not be charged again.');
        try {
          const complete = await verifyPayment(pendingPaymentReference);
          if (complete) return;
          if (pendingPaymentGateway === 'paystack' && window.PaystackPop && pendingAccessCode) {
            hidePaymentProcessing();
            const popup = new PaystackPop();
            popup.resumeTransaction(pendingAccessCode, {
              onSuccess: () => { showPaymentProcessing(); pollPayment(pendingPaymentReference, 0); },
              onCancel: () => reopenCheckoutForRetry('Payment was not completed. Your reservation is saved, and you can safely try again.'),
              onError: error => reopenCheckoutForRetry(error && error.message ? error.message : 'Paystack could not open checkout. Please try again.')
            });
              }
        } catch (error) {
          hidePaymentProcessing();
          if (message) message.textContent = error.message;
        } finally {
          if ((!receiptPanel || receiptPanel.hidden) && (!checkoutModal || !checkoutModal.hidden)) {
            submit.disabled = false;
            submit.textContent = 'Check payment status';
          }
        }
        return;
      }
      const termsCheckbox = form.querySelector('[name="accept_terms"]');
      if (termsCheckbox && !termsCheckbox.checked) { if (message) message.textContent = 'Please agree to the Terms and Conditions before continuing.'; termsCheckbox.focus(); return; }
      const checkoutFields = form.querySelector('.nesta-customer-checkout-fields');
      if (checkoutFields && checkoutFields.hidden) {
        const termsCheckbox = form.querySelector('[name="accept_terms"]');
        if (termsCheckbox && !termsCheckbox.checked) { if (message) message.textContent = 'Please agree to the Terms and Conditions before continuing.'; termsCheckbox.focus(); return; }
        if (!plan || !plan.value) { if (message) message.textContent = 'Please select a plan.'; return; }
        if (!start || !start.value || !end || !end.value) { if (message) message.textContent = 'Please select your booking dates.'; return; }
        if (end.value < start.value) { if (message) message.textContent = 'End date must be on or after the start date.'; return; }
        defaultEndDate();
        const available = await checkDateAvailability();
        if (!available) { if (message) message.textContent = 'Please select an available start date.'; return; }
        checkoutFields.hidden = false;
        checkoutFields.querySelectorAll('[data-checkout-required]').forEach(field => { field.required = true; });
        submit.textContent = 'Make Payment';
        if (message) message.textContent = 'Enter your contact details and choose your payment method to continue.';
        const firstField = checkoutFields.querySelector('input,select');
        if (firstField) firstField.focus();
        return;
      }
      if (!plan || !plan.value) { if (message) message.textContent = 'Please select a plan.'; return; }
      if (!start || !start.value) { if (message) message.textContent = 'Please select your booking date.'; return; }
      // Recalculate immediately before building the booking payload.
      defaultEndDate();
      if (!end || !end.value || end.value < start.value) { if (message) message.textContent = 'The booking end date could not be calculated. Please reselect the start date.'; return; }
      if (plan.value === 'hour' && (!startTime || !startTime.value || !endTime || !endTime.value || startTime.value < businessOpen || endTime.value > businessClose)) {
        if (message) message.textContent = 'Choose an hourly start time and duration within business hours (' + businessOpen + '–' + businessClose + ').';
        if (startTime) startTime.focus();
        return;
      }
      const dateAvailable = await checkDateAvailability();
      if (!dateAvailable) { if (message) message.textContent = 'Please select an available start date.'; return; }
      calculate();
      const payload = Object.fromEntries(new FormData(form).entries());
      payload.package_id = Number(form.dataset.package);
      if (appliedCoupon) payload.coupon_code = appliedCoupon;
      else delete payload.coupon_code;
      submit.disabled = true;
      if (checkoutModal) checkoutModal.classList.add('is-processing');
      submit.textContent = 'Processing…';
      showPaymentProcessing('Securing your reservation and preparing payment…');
      try {
        const response = await fetch(NestaWSB.restUrl + 'bookings', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload)
        });
        const result = await readJsonResponse(response, 'Booking submission');
        if (!response.ok) throw new Error(result.message || 'Unable to create booking.');
        if (!result.payment) {
          hidePaymentProcessing();
          if (message) message.textContent = result.message + ' Reference: ' + result.booking_ref + '. Amount due: ₦' + money(result.total) + '.';
          submit.disabled = false;
          submit.textContent = 'Submit booking request';
          return;
        }
        pendingPaymentReference = result.payment.reference;
        pendingPaymentGateway = result.payment.gateway || 'paystack';
        if (pendingPaymentGateway === 'opay') {
          if (!result.payment.checkout_url) throw new Error('OPay did not return a secure checkout link. Please contact Nesta before trying again.');
          hidePaymentProcessing();
          window.location.assign(result.payment.checkout_url);
          return;
        }
        pendingAccessCode = result.payment.access_code;
        if (!window.PaystackPop) throw new Error('Secure checkout could not load. Your booking reference is saved; please refresh the page and use Check payment status.');
        hidePaymentProcessing();
        // Keep the same Nesta checkout modal open while Paystack displays its
        // secure hosted payment interface above it.
        const popup = new PaystackPop();
        popup.resumeTransaction(result.payment.access_code, {
          onSuccess: () => { showPaymentProcessing(); pollPayment(result.payment.reference, 0); },
          onCancel: () => reopenCheckoutForRetry('Payment was not completed. Your reservation is saved, and you can safely try again.'),
          onError: error => reopenCheckoutForRetry(error && error.message ? error.message : 'Paystack could not open checkout. Please try again.')
        });
      } catch (error) {
        // Hide the processing panel whenever booking/payment initialization fails.
        // Otherwise the spinner remains visible below the customer fields.
        hidePaymentProcessing();
        if (checkoutModal) checkoutModal.classList.remove('is-processing');
        if (message) message.textContent = error.message;
        submit.disabled = false;
        submit.textContent = pendingPaymentReference ? 'Check payment status' : 'Make Payment';
      }
    });
    const returnParams = new URLSearchParams(window.location.search);
    const opayReturnReference = returnParams.get('reference');
    if (returnParams.get('nesta_opay_return') === '1' && opayReturnReference) {
      pendingPaymentReference = opayReturnReference;
      pendingPaymentGateway = 'opay';
      showPaymentProcessing('Welcome back. Nesta is verifying your OPay payment securely. Please wait.');
      pollPayment(opayReturnReference, 0);
    }
    calculate();
  }

  function initBookingModals() {
    document.querySelectorAll('.nesta-booking-modal').forEach(modal => {
      if (modal.dataset.nestaModalReady === '1') return;
      modal.dataset.nestaModalReady = '1';
      const form = modal.querySelector('.nesta-detail-booking-form');
      const plan = form && form.querySelector('[name="period"]');
      const open = selectedPeriod => {
        if (selectedPeriod && plan) {
          plan.value = selectedPeriod;
          plan.dispatchEvent(new Event('change', { bubbles: true }));
          document.querySelectorAll('.nesta-plan-option').forEach(item => item.classList.toggle('is-selected', item.dataset.period === selectedPeriod));
        }
        modal.classList.add('is-open');
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('nesta-modal-open');
        const first = modal.querySelector('select,input,button');
        if (first) window.setTimeout(() => first.focus(), 50);
      };
      const close = () => {
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('nesta-modal-open');
      };
      document.querySelectorAll('.nesta-open-booking').forEach(trigger => {
        if (trigger.dataset.nestaBound === '1') return;
        trigger.dataset.nestaBound = '1';
        trigger.addEventListener('click', () => open());
      });
      document.querySelectorAll('.nesta-plan-option').forEach(option => {
        if (option.dataset.nestaBound === '1') return;
        option.dataset.nestaBound = '1';
        option.addEventListener('click', () => open(option.dataset.period));
      });
      modal.querySelectorAll('[data-nesta-close]').forEach(node => node.addEventListener('click', close));
      document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && modal.classList.contains('is-open')) close();
      });
    });
  }

  const bootBooking = () => { document.querySelectorAll('.nesta-detail-booking-form').forEach(initBookingForm); initBookingModals(); };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', bootBooking, { once: true });
  else bootBooking();
  // Elementor and some optimization plugins can insert the dedicated booking
  // form after DOMContentLoaded. Observe late insertions without reinitializing
  // forms that already have their data.nestaReady guard.
  if (window.MutationObserver && document.documentElement) {
    const bookingObserver = new MutationObserver(records => {
      if (records.some(record => record.addedNodes && record.addedNodes.length)) bootBooking();
    });
    bookingObserver.observe(document.documentElement, { childList: true, subtree: true });
  }
  document.addEventListener('elementor/frontend/init', () => {
    if (window.elementorFrontend && window.elementorFrontend.hooks) {
      window.elementorFrontend.hooks.addAction('frontend/element_ready/global', ($scope) => {
        $scope[0].querySelectorAll('.nesta-detail-booking-form').forEach(initBookingForm);
      });
    }
  });
})();
