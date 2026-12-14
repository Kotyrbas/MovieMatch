(() => {
  const tr = typeof window.mmTr === "function" ? window.mmTr : (pl) => pl;
  const openBtn = document.querySelector("#account-delete-open");
  const dialog = document.querySelector("#account-delete-dialog");
  const form = document.querySelector("#account-delete-form");
  const passwordInput = document.querySelector("#account-delete-password");
  const submitBtn = document.querySelector("#account-delete-submit");

  if (!openBtn || !dialog || !form) {
    return;
  }

  function openDialog() {
    if (dialog.open) return;
    dialog.showModal();
    passwordInput?.focus();
  }

  function closeDialog() {
    if (!dialog.open) return;
    dialog.close();
  }

  openBtn.addEventListener("click", openDialog);

  for (const closeBtn of dialog.querySelectorAll("[data-close-account-dialog]")) {
    closeBtn.addEventListener("click", closeDialog);
  }

  dialog.addEventListener("close", () => {
    if (!dialog.open) {
      openBtn.focus({ preventScroll: true });
    }
  });

  dialog.addEventListener("click", (event) => {
    if (event.target !== dialog) return;
    const bounds = dialog.getBoundingClientRect();
    if (
      event.clientX < bounds.left ||
      event.clientX > bounds.right ||
      event.clientY < bounds.top ||
      event.clientY > bounds.bottom
    ) {
      closeDialog();
    }
  });

  form.addEventListener("submit", () => {
    if (submitBtn) {
      submitBtn.disabled = true;
      submitBtn.textContent = tr("Usuwanie konta…", "Deleting account…");
    }
  });

  if (dialog.dataset.openOnLoad === "1") {
    openDialog();
  }
})();
