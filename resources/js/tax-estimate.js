// The payroll tax estimate follows what HR types (ADR 0065). The same sums as
// App\Support\PayrollTax: whole cents, each tax rounded half up for one person,
// then times the people. Only shows: nothing here is sent or charged.
const money = (cents) => (cents / 100).toLocaleString('en-US', { style: 'currency', currency: 'USD' });
const divide = (amount, by) => Math.floor((2 * amount + by) / (2 * by));
const tax = (wages, rates) => rates.reduce((sum, bps) => sum + divide(wages * bps, 10000), 0);

export const estimate = (cents, people, cover, rates, overLimit = false) => {
    const social = overLimit ? 0 : rates.social;
    const theirs = [rates.income, social, rates.medicare, rates.otherEmployee];
    const wages = cover === 'employee' ? cents : divide(cents * 10000, 10000 - theirs.reduce((a, b) => a + b, 0));
    const employerTax = tax(wages, [social, rates.medicare, rates.otherEmployer]);
    const extra = wages - cents;
    const each = { credits: cents, wages, extra, employer_tax: employerTax, employee_tax: cover === 'employee' ? tax(wages, theirs) : 0, total: cents + extra + employerTax };

    return Object.fromEntries(Object.entries(each).map(([name, value]) => [name, value * people]));
};

const typed = (value) => {
    const match = value.trim().match(/^(\d{1,7})(?:\.(\d{1,2}))?$/);
    return match ? Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0')) : 0;
};

document.querySelectorAll('[data-tax-estimate]').forEach((box) => {
    const form = box.closest('form');
    if (!form) return;
    const rates = JSON.parse(box.dataset.taxEstimate);
    const { taxMode: mode } = box.dataset;

    // [cents, how many people] for each amount in the form.
    const gifts = () => {
        if (mode === 'monthly') return [...form.querySelectorAll('input[data-cents]:checked')].map((box) => [Number(box.dataset.cents), 1]);
        const cents = typed(form.querySelector(mode === 'buy' ? '[name="purchase_amount"]' : '[name="amount"]').value);
        if (mode !== 'bulk') return [[cents, 1]];
        const everyone = form.querySelector('[name="recipients"]:checked')?.value === 'all';
        return [[cents, everyone ? Number(box.dataset.taxEveryone) : form.querySelectorAll('[name="employee_ids[]"]:checked').length]];
    };
    const sum = (cover, overLimit = false) => gifts().map(([cents, people]) => estimate(cents, people, cover, rates, overLimit))
        .reduce((all, one) => Object.fromEntries(Object.keys(one).map((name) => [name, (all[name] ?? 0) + one[name]])), {});

    const update = () => {
        for (const cover of ['employee', 'employer']) {
            const now = sum(cover);
            box.querySelectorAll(`[data-tax-way="${cover}"] [data-tax]`).forEach((el) => { el.textContent = money(now[el.dataset.tax] ?? 0); });
            box.querySelector(`[data-tax-over="${cover}"]`).textContent = money(sum(cover, true).total ?? 0);
        }
    };
    form.addEventListener('input', update);
    form.addEventListener('change', update);   // also after the occasion fills in its amount
    update();
});
