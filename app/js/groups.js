(() => {
  const tr = typeof window.mmTr === "function" ? window.mmTr : (pl) => pl;
  const dialog = document.querySelector("#create-group-dialog");
  const openBtn = document.querySelector("#open-create-group-btn");
  const closeBtn = document.querySelector("#close-create-group-dialog");
  const cancelBtn = document.querySelector("#cancel-create-group-dialog");
  const nameInput = document.querySelector("#create-group-name");
  const hintEl = document.querySelector("#create-group-hint");
  const submitBtn = document.querySelector("#submit-create-group-btn");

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

  function syncRoomTypeFeedback() {
    const selected = dialog.querySelector('input[name="is_temporary"]:checked');
    const isTemporary = selected && selected.value === "1";

    if (hintEl) {
      hintEl.textContent = isTemporary
        ? tr(
            "Wybrano: Tymczasowe lobby — usuwa się automatycznie po 6 godzinach braku aktywności. Kod i link dostaniesz od razu.",
            "Selected: Temporary lobby — automatically deleted after 6 hours of inactivity. You'll get a code and link right away.",
          )
        : tr(
            "Wybrano: Grupa stała — zostaje na koncie bez limitu czasu. Jako administrator zarządzasz uczestnikami i zaproszeniami.",
            "Selected: Permanent group — stays in your account indefinitely. As admin, you manage members and invitations.",
          );
    }
    if (submitBtn) {
      submitBtn.textContent = isTemporary
        ? tr("Utwórz tymczasowe lobby", "Create temporary lobby")
        : tr("Utwórz grupę stałą", "Create permanent group");
    }
  }

  for (const radio of dialog.querySelectorAll('input[name="is_temporary"]')) {
    radio.addEventListener("change", syncRoomTypeFeedback);
  }
  syncRoomTypeFeedback();
})();
