export function mount(main, url) {
  const controller = new AbortController();
  let active = true;
  let dialogOpen = false;
  main.querySelectorAll('.remove-review-btn').forEach(button => {
    button.addEventListener('click', async () => {
      if (dialogOpen) return;
      dialogOpen = true;
      const confirmation = await window.FixItSwalDark.fire({
        isDanger: true,
        title: 'Remove review permanently?',
        text: 'This will hide the review and recalculate the worker rating score.',
        input: 'text', inputLabel: 'Type REMOVE to confirm', inputPlaceholder: 'REMOVE',
        showCancelButton: true, confirmButtonText: 'Remove review', cancelButtonText: 'Cancel',
        inputValidator: value => value !== 'REMOVE' ? 'You must type REMOVE to continue.' : null
      });
      dialogOpen = false;
      if (!active || !confirmation.isConfirmed) return;
      const form = document.createElement('form');
      form.method = 'POST';
      form.action = url.href;
      for (const [name, value] of Object.entries({ csrf_token: window.APP_CSRF_TOKEN,
        action: 'remove_review', report_id: button.dataset.reportId })) {
        const input = document.createElement('input');
        input.type = 'hidden'; input.name = name; input.value = value;
        form.append(input);
      }
      main.append(form);
      form.submit();
    }, { signal: controller.signal });
  });
  return () => { active = false; controller.abort(); if (dialogOpen) window.Swal?.close(); };
}
