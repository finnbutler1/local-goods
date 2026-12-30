// "Repeat last month" (ADR 0061): the total, what is missing and the link that
// fills in the Buy form follow the ticks. Only shows: the server works out
// every amount again and decides.
const form = document.querySelector('[data-monthly]');
const total = form?.querySelector('[data-monthly-total]');

if (total) {
    const money = (cents) => `$${(cents / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
    const show = (name, cents) => {
        form.querySelector(`[data-monthly-${name}]`).hidden = cents <= 0;
    };

    form.addEventListener('change', () => {
        const ticked = [...form.querySelectorAll('input[data-cents]:checked')];
        const sum = ticked.reduce((all, box) => all + Number(box.dataset.cents), 0);
        const missing = sum - Number(form.dataset.balance);
        const over = 'budget' in form.dataset ? sum - Number(form.dataset.budget) : 0;

        total.textContent = money(sum);
        form.querySelector('[data-monthly-people]').textContent = ticked.length === 1 ? '1 person ticked' : `${ticked.length} people ticked`;
        show('short', missing);
        show('over', over);
        form.querySelectorAll('[data-monthly-missing]').forEach((el) => { el.textContent = money(Math.max(0, missing)); });
        form.querySelector('[data-monthly-over-by]').textContent = money(Math.max(0, over));
        const buy = form.querySelector('[data-monthly-buy]');
        buy.href = `${buy.dataset.monthlyBuy}?buy=${(Math.max(0, missing) / 100).toFixed(2)}#buy`;
    });
}
