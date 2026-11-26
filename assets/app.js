document.querySelectorAll('.booking-form').forEach((form) => {
  const pickup = form.querySelector('[name="pickup_date"]');
  const ret = form.querySelector('[name="return_date"]');
  const total = document.getElementById('totalPrice');
  const rate = Number(form.dataset.rate || 0);
  const update = () => {
    if (!pickup || !ret || !total) return;
    if (pickup.value) ret.min = new Date(new Date(pickup.value + 'T00:00:00').getTime() + 86400000).toISOString().slice(0, 10);
    if (pickup.value && ret.value && ret.value > pickup.value) {
      const days = Math.round((new Date(ret.value + 'T00:00:00') - new Date(pickup.value + 'T00:00:00')) / 86400000);
      total.textContent = 'ETB ' + new Intl.NumberFormat(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(days * rate);
    } else total.textContent = 'ETB 0.00';
  };
  pickup?.addEventListener('change', update);
  ret?.addEventListener('change', update);
});
