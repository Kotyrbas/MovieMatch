(() => {
  const tr = typeof window.mmTr === "function" ? window.mmTr : (pl) => pl;
  const deleteBtn = document.querySelector("#open-delete-group-btn");
  const deleteDialog = document.querySelector("#delete-group-dialog");
  const cancelDeleteBtn = document.querySelector("#cancel-delete-group-dialog");
  const copyFeedback = document.querySelector("#manage-copy-feedback");

  if (deleteBtn && deleteDialog) {
    deleteBtn.addEventListener("click", () => {
      if (!deleteDialog.open) deleteDialog.showModal();
    });
    if (cancelDeleteBtn) {
      cancelDeleteBtn.addEventListener("click", () => deleteDialog.close());
    }
    deleteDialog.addEventListener("click", (event) => {
      if (event.target !== deleteDialog) return;
      const rect = deleteDialog.getBoundingClientRect();
      if (
        event.clientX < rect.left ||
        event.clientX > rect.right ||
        event.clientY < rect.top ||
        event.clientY > rect.bottom
      ) {
        deleteDialog.close();
      }
    });
  }

  for (const btn of document.querySelectorAll("[data-copy-value]")) {
    btn.addEventListener("click", async () => {
      const value = btn.getAttribute("data-copy-value") || "";
      if (!value) return;
      try {
        if (navigator.clipboard && typeof navigator.clipboard.writeText === "function") {
          await navigator.clipboard.writeText(value);
        } else {
          const tmp = document.createElement("textarea");
          tmp.value = value;
          tmp.style.position = "fixed";
          tmp.style.opacity = "0";
          document.body.append(tmp);
          tmp.select();
          document.execCommand("copy");
          tmp.remove();
        }
        if (copyFeedback) {
          copyFeedback.textContent = tr("Skopiowano link zaproszeniowy do schowka.", "Invite link copied to clipboard.");
        }
      } catch {
        if (copyFeedback) {
          copyFeedback.textContent = tr(
            "Nie udało się skopiować automatycznie — skopiuj link ręcznie.",
            "Could not copy automatically — please copy the link manually.",
          );
        }
      }
    });
  }

  for (const form of document.querySelectorAll("form[data-confirm-submit]")) {
    form.addEventListener("submit", (event) => {
      const msg = form.getAttribute("data-confirm-submit");
      if (msg && !window.confirm(msg)) {
        event.preventDefault();
      }
    });
  }
})();
