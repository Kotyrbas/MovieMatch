(() => {
  const dialog = document.querySelector("#create-group-dialog");
  const openBtn = document.querySelector("#open-create-group-btn");
  const closeBtn = document.querySelector("#close-create-group-dialog");
  const cancelBtn = document.querySelector("#cancel-create-group-dialog");
  const nameInput = document.querySelector("#create-group-name");
  const hintEl = document.querySelector("#create-group-hint");

  if (!dialog) return;

  let returnFocus = null;

  function openDialog(trigger) {
    returnFocus = trigger || openBtn;
    if (!dialog.open) {
      dialog.showModal();
    }
    if (nameInput) {
      nameInput.focus();
    }
  }

  function closeDialog() {
    if (dialog.open) {
      dialog.close();
    }
  }

  if (openBtn) {
    openBtn.addEventListener("click", () => openDialog(openBtn));
  }

  for (const extraOpen of document.querySelectorAll("[data-open-create-group]")) {
    extraOpen.addEventListener("click", (event) => openDialog(event.currentTarget));
  }

  if (closeBtn) closeBtn.addEventListener("click", closeDialog);
  if (cancelBtn) cancelBtn.addEventListener("click", closeDialog);

  dialog.addEventListener("click", (event) => {
    if (event.target !== dialog) return;
    const rect = dialog.getBoundingClientRect();
    if (
      event.clientX < rect.left ||
      event.clientX > rect.right ||
      event.clientY < rect.top ||
      event.clientY > rect.bottom
    ) {
      closeDialog();
    }
  });

  dialog.addEventListener("close", () => {
    if (returnFocus && typeof returnFocus.focus === "function") {
      returnFocus.focus();
      returnFocus = null;
    }
  });

  if (hintEl) {
    for (const radio of dialog.querySelectorAll('input[name="is_temporary"]')) {
      radio.addEventListener("change", () => {
        if (radio.checked && radio.value === "1") {
          hintEl.textContent = "Lobby tymczasowe usuwa się automatycznie po 6 godzinach braku aktywności. Kod i link dostaniesz od razu.";
        } else if (radio.checked) {
          hintEl.textContent = "Grupa stała zostaje na koncie bez limitu czasu. Jako administrator możesz dodawać i usuwać uczestników oraz akceptować prośby.";
        }
      });
    }
  }
})();
