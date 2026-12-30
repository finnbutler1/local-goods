// The employee list (ADR 0061): a file that is too big is stopped before it is
// sent. The server checks the size again.
const input = document.querySelector('input[type="file"][data-most-bytes]');

input?.addEventListener('change', () => {
    const size = input.files[0]?.size ?? 0;
    input.setCustomValidity(size > Number(input.dataset.mostBytes) ? input.dataset.tooBig : '');
    input.reportValidity();
});
