(function () {
  const money = value => new Intl.NumberFormat('en-NG', { maximumFractionDigits: 0 }).format(Math.max(0, Number(value) || 0));
  const formatDate = value => {
    if (!value) return '--';
    const date = new Date(value + 'T12:00:00');
    return Number.isNaN(date.getTime()) ? '--' : date.toLocaleDateString('en-NG', { day: 'numeric', month: 'short', year: 'numeric' });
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
    if (period === 'hour') return 0;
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
    const durationLabel = form.querySelector('.nesta-duration-label');
    const hourFields = form.querySelector('.nesta-hour-fields');
    const couponInput = form.querySelector('[name="coupon_code"]');
    const couponButton = form.querySelector('.nesta-coupon-apply');
    const couponMessage = form.querySelector('.nesta-coupon-message');
    const message = form.querySelector('.nesta-booking-message');
    const availabilityMessage = form.querySelector('.nesta-availability-message');
    let selectedDateAvailable = null;
    const submit = form.querySelector('button[type="submit"]');
    let unitPrice = 0;
    let discount = 0;
    let appliedCoupon = '';

    const summary = (selector, value) => { const node = form.querySelector(selector); if (node) node.textContent = value; };
    const calculate = () => {
      const period = plan ? plan.value : '';
      const selected = plan && plan.selectedOptions ? plan.selectedOptions[0] : null;
      unitPrice = selected ? Number(selected.dataset.price || 0) : 0;
      const isHour = period === 'hour';
      if (hourFields) hourFields.hidden = !isHour;
      if (durationField) durationField.hidden = isHour;
      if (startTime) startTime.required = isHour;
      if (endTime) endTime.required = isHour;
      if (durationInput) durationInput.required = !isHour;
      const durationUnit = period === 'week' ? 'week' : (period === 'month' ? 'month' : 'day');
      const selectedDuration = bookingUnits(period, durationInput ? durationInput.value : 1);
      if (durationLabel) durationLabel.textContent = selectedDuration + ' ' + durationUnit + (selectedDuration === 1 ? '' : 's');
      let units = (start && start.value && end && end.value) ? selectedDuration : 0;
      if (isHour) {
        units = 0;
        if (startTime && endTime && startTime.value && endTime.value && endTime.value > startTime.value) {
          const [sh, sm] = startTime.value.split(':').map(Number);
          const [eh, em] = endTime.value.split(':').map(Number);
          units = Math.ceil(((eh * 60 + em) - (sh * 60 + sm)) / 60);
        }
      }
      const subtotal = unitPrice * Math.max(0, units);
      discount = Math.min(discount, subtotal);
      summary('[data-summary-plan]', selected && selected.value ? selected.textContent.split('—')[0].trim() : 'Please select a plan');
      summary('[data-summary-start]', formatDate(start && start.value));
      summary('[data-summary-end]', formatDate(end && end.value));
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
        const response = await fetch(url); const result = await response.json();
        if (!response.ok) throw new Error(result.message || 'Could not check availability.');
        selectedDateAvailable = !!result.available;
        if (availabilityMessage) { availabilityMessage.textContent = result.available ? 'This start date is available.' : (result.reason || result.holiday || 'This date is unavailable.'); availabilityMessage.classList.toggle('is-error', !result.available); availabilityMessage.classList.toggle('is-success', !!result.available); }
        return !!result.available;
      } catch (error) { selectedDateAvailable = null; if (availabilityMessage) availabilityMessage.textContent = 'Availability will be confirmed before reservation.'; return true; }
    };

    const clearCoupon = () => {
      discount = 0; appliedCoupon = '';
      if (couponMessage) { couponMessage.textContent = ''; couponMessage.className = 'nesta-coupon-message'; }
      calculate();
    };

    if (plan) plan.addEventListener('change', () => { clearCoupon(); defaultEndDate(); });
    if (start) start.addEventListener('change', () => { clearCoupon(); defaultEndDate(); checkDateAvailability(); });
    if (durationInput) durationInput.addEventListener('change', () => { clearCoupon(); defaultEndDate(); });
    if (end) end.addEventListener('change', () => { clearCoupon(); calculate(); });
    [startTime, endTime].forEach(el => el && el.addEventListener('change', () => { clearCoupon(); calculate(); }));

    form.querySelectorAll('.nesta-plan-option').forEach(button => {
      button.addEventListener('click', () => {
        if (!plan) return;
        plan.value = button.dataset.period;
        plan.dispatchEvent(new Event('change', { bubbles: true }));
        form.querySelectorAll('.nesta-plan-option').forEach(item => item.classList.toggle('is-selected', item === button));
      });
    });

    if (couponInput) couponInput.addEventListener('input', () => { if (appliedCoupon && couponInput.value.trim().toUpperCase() !== appliedCoupon) clearCoupon(); });

    if (couponButton) couponButton.addEventListener('click', async () => {
      const code = couponInput ? couponInput.value.trim().toUpperCase() : '';
      const subtotal = Number(form.dataset.subtotal || 0);
      if (!code) { if (couponMessage) couponMessage.textContent = 'Enter a coupon code first.'; return; }
      if (!subtotal) { if (couponMessage) couponMessage.textContent = 'Select a plan and dates first.'; return; }
      couponButton.disabled = true; couponButton.textContent = 'Checking…';
      try {
        const response = await fetch(NestaWSB.restUrl + 'coupons/validate', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ code, subtotal }) });
        const result = await response.json();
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

    form.addEventListener('submit', async event => {
      event.preventDefault();
      if (!plan || !plan.value) { if (message) message.textContent = 'Please select a plan.'; return; }
      if (!start || !start.value || !end || !end.value) { if (message) message.textContent = 'Please select your booking dates.'; return; }
      if (end.value < start.value) { if (message) message.textContent = 'End date must be on or after the start date.'; return; }
      defaultEndDate();
      const dateAvailable = await checkDateAvailability();
      if (!dateAvailable) { if (message) message.textContent = 'Please select an available start date.'; return; }
      calculate();
      const payload = Object.fromEntries(new FormData(form).entries());
      payload.package_id = Number(form.dataset.package);
      if (appliedCoupon) payload.coupon_code = appliedCoupon;
      else delete payload.coupon_code;
      submit.disabled = true; submit.textContent = 'Please wait…';
      if (message) message.textContent = 'Checking availability and preparing your reservation…';
      try {
        const response = await fetch(NestaWSB.restUrl + 'bookings', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
        const result = await response.json();
        if (!response.ok) throw new Error(result.message || 'Unable to create booking.');
        if (message) message.textContent = result.message + ' Booking reference: ' + result.booking_ref + '. Amount due: ₦' + money(result.total) + '. This is not a payment confirmation.';
      } catch (error) {
        if (message) message.textContent = error.message;
      } finally { submit.disabled = false; submit.textContent = 'Continue to payment'; }
    });
    calculate();
  }

  function initBookingModals() {
    document.querySelectorAll('.nesta-booking-modal').forEach(modal => {
      if (modal.dataset.nestaModalReady === '1') return;
      modal.dataset.nestaModalReady = '1';
      const open = () => { modal.classList.add('is-open'); modal.setAttribute('aria-hidden', 'false'); document.body.classList.add('nesta-modal-open'); const first = modal.querySelector('select,input,button'); if (first) window.setTimeout(() => first.focus(), 50); };
      const close = () => { modal.classList.remove('is-open'); modal.setAttribute('aria-hidden', 'true'); document.body.classList.remove('nesta-modal-open'); };
      const trigger = document.querySelector('.nesta-open-booking');
      if (trigger) trigger.addEventListener('click', open);
      document.querySelectorAll('[data-nesta-close]').forEach(node => node.addEventListener('click', close));
      document.addEventListener('keydown', event => { if (event.key === 'Escape' && modal.classList.contains('is-open')) close(); });
      const heroTrigger = document.querySelector('.nesta-hero-book-trigger');
      if (heroTrigger) heroTrigger.addEventListener('click', event => { event.preventDefault(); open(); });
    });
  }

  document.addEventListener('DOMContentLoaded', () => { document.querySelectorAll('.nesta-detail-booking-form').forEach(initBookingForm); initBookingModals(); });
  document.addEventListener('elementor/frontend/init', () => {
    if (window.elementorFrontend && window.elementorFrontend.hooks) {
      window.elementorFrontend.hooks.addAction('frontend/element_ready/global', ($scope) => {
        $scope[0].querySelectorAll('.nesta-detail-booking-form').forEach(initBookingForm);
      });
    }
  });
})();
