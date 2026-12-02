(() => {
  if (new URLSearchParams(location.search).get("demo") === "guest") {
    location.replace("login.html");
    return;
  }

  const storageKey = "moviematch-demo-account-deletion-deadline";
  const undoPeriod = 24 * 60 * 60 * 1000;
  const dateFormat = new Intl.DateTimeFormat("pl-PL", { dateStyle: "medium", timeStyle: "short" });
  const activeSection = document.getElementById("account-active");
  const activeTitle = document.getElementById("account-delete-title");
  const deleteButton = document.getElementById("account-delete");
  const deletionSection = document.getElementById("account-deletion");
  const deletionTitle = document.getElementById("account-deletion-title");
  const deletionDescription = document.getElementById("account-deletion-description");
  const deadlineLabel = document.getElementById("account-deletion-deadline");
  const undoButton = document.getElementById("account-deletion-undo");
  const notice = document.getElementById("account-notice");
  const error = document.getElementById("account-error");
  const dialog = document.getElementById("account-delete-dialog");
  let deadlineTimer;

  function readDeadline() {
    const stored = localStorage.getItem(storageKey);
    if (stored === null) return null;
    const deadline = Number(stored);
    if (!Number.isSafeInteger(deadline) || deadline <= 0 || deadline > 8.64e15) {
      throw new Error("Nieprawidłowy termin w pamięci przeglądarki.");
    }
    return deadline;
  }

  function render(deadline) {
    clearTimeout(deadlineTimer);
    activeSection.hidden = deadline !== null;
    deletionSection.hidden = deadline === null;
    if (deadline === null) return;

    if (dialog.open) dialog.close();
    const remaining = deadline - Date.now();
    const pending = remaining > 0;
    deletionTitle.textContent = pending ? "Usunięcie konta zaplanowane" : "Termin cofnięcia usunięcia minął";
    deletionDescription.textContent = pending
      ? "Czas na cofnięcie wynosi 24 godziny od zlecenia."
      : "W tym widoku demonstracyjnym zakończył się czas na cofnięcie decyzji.";
    const date = new Date(deadline);
    deadlineLabel.dateTime = date.toISOString();
    deadlineLabel.textContent = dateFormat.format(date);
    const undoHadFocus = document.activeElement === undoButton;
    undoButton.hidden = !pending;
    if (pending) deadlineTimer = setTimeout(sync, Math.min(remaining, undoPeriod));
    else if (undoHadFocus) deletionTitle.focus();
  }

  function sync() {
    try {
      render(readDeadline());
      error.textContent = "";
    } catch {
      clearTimeout(deadlineTimer);
      activeSection.hidden = true;
      deletionSection.hidden = true;
      error.textContent = "Nie udało się odczytać stanu konta w przeglądarce. Odśwież stronę, aby spróbować ponownie.";
    }
  }

  deleteButton.addEventListener("click", () => dialog.showModal());
  document.getElementById("account-cancel").addEventListener("click", () => dialog.close());
  document.getElementById("account-confirm").addEventListener("click", () => {
    dialog.close();
    notice.textContent = "";
    error.textContent = "";
    try {
      let deadline = readDeadline();
      if (deadline === null) {
        deadline = Date.now() + undoPeriod;
        localStorage.setItem(storageKey, String(deadline));
      }
      render(deadline);
      deletionTitle.focus();
    } catch {
      error.textContent = "Nie udało się zaplanować usunięcia w tej przeglądarce. Spróbuj ponownie.";
    }
  });

  undoButton.addEventListener("click", () => {
    notice.textContent = "";
    error.textContent = "";
    try {
      const deadline = readDeadline();
      if (deadline === null || deadline <= Date.now()) {
        render(deadline);
        (deadline === null ? activeTitle : deletionTitle).focus();
        return;
      }
      localStorage.removeItem(storageKey);
      render(null);
      notice.textContent = "Usunięcie konta zostało cofnięte.";
      activeTitle.focus();
    } catch {
      error.textContent = "Nie udało się cofnąć usunięcia w tej przeglądarce. Spróbuj ponownie.";
    }
  });

  window.addEventListener("storage", (event) => {
    if (event.key === storageKey || event.key === null) {
      notice.textContent = "";
      sync();
    }
  });
  window.addEventListener("pageshow", sync);
  document.addEventListener("visibilitychange", () => { if (!document.hidden) sync(); });
  sync();
})();
