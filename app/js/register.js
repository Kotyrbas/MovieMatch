const form = document.querySelector("#registration-form");
const email = document.querySelector("#register-email");
const username = document.querySelector("#register-username");
const password = document.querySelector("#register-password");
const confirmation = document.querySelector("#register-confirmation");
const formStatus = document.querySelector("#registration-status");
const submitButton = form.querySelector('button[type="submit"]');
const fields = [email, username, password, confirmation];
const isPhpForm = form.dataset.phpForm === "true";

let isSubmitting = false;

function validationMessage(field) {
  if (field === email) {
    if (!email.value.trim()) return "Podaj adres e-mail.";
    if (email.validity.typeMismatch) return "Podaj adres e-mail w poprawnym formacie, np. adres@example.com.";
  } else if (field === username) {
    const trimmed = username.value.trim();
    if (!trimmed) return "Podaj nazwę użytkownika.";
    if (isPhpForm && (trimmed.length < 3 || trimmed.length > 50)) {
      return "Nazwa użytkownika musi mieć od 3 do 50 znaków.";
    }
    if (isPhpForm && !/^[a-zA-Z0-9._-]+$/.test(trimmed)) {
      return "Nazwa użytkownika może zawierać tylko litery, cyfry oraz znaki . _ -";
    }
  } else if (field === password) {
    if (password.validity.valueMissing) return "Podaj hasło.";
    if (isPhpForm && window.MovieMatchPasswordPolicy) {
      return window.MovieMatchPasswordPolicy.errorMessage(
        password.value,
        form.dataset.currentYear,
        "Podaj hasło."
      );
    }
    if (isPhpForm && password.value.length < 26) return "Hasło nie spełnia wymagań bezpieczeństwa.";
  } else if (field === confirmation) {
    if (confirmation.validity.valueMissing) return "Powtórz hasło.";
    if (confirmation.value !== password.value) return "Hasła muszą być identyczne.";
  }

  return "";
}

function showFieldError(field, message) {
  const error = document.getElementById(field.getAttribute("aria-describedby"));
  error.textContent = message;
  error.hidden = !message;

  if (message) field.setAttribute("aria-invalid", "true");
  else field.removeAttribute("aria-invalid");
}

function setStatus(message, tone = "muted") {
  formStatus.textContent = message;
  formStatus.classList.remove("text-muted", "text-error", "text-match");
  if (tone === "error") formStatus.classList.add("text-error");
  else if (tone === "match") formStatus.classList.add("text-match");
  else formStatus.classList.add("text-muted");
}

form.addEventListener("submit", async (event) => {
  event.preventDefault();
  if (isSubmitting) return;

  let firstInvalidField = null;

  for (const field of fields) {
    const message = validationMessage(field);
    showFieldError(field, message);
    if (message) firstInvalidField ??= field;
  }

  if (firstInvalidField) {
    setStatus("Sprawdź oznaczone pola.", "error");
    firstInvalidField.focus();
    return;
  }

  if (!isPhpForm) {
    setStatus("Formularz jest poprawny. Rejestracja będzie dostępna po podłączeniu serwera.", "muted");
    return;
  }

  isSubmitting = true;
  submitButton.disabled = true;
  setStatus("Tworzenie konta…", "muted");

  try {
    const response = await fetch(form.getAttribute("action") || "register.php", {
      method: "POST",
      body: new FormData(form),
      headers: {
        Accept: "application/json",
        "X-Requested-With": "XMLHttpRequest",
      },
    });

    const data = await response.json().catch(() => null);

    if (response.ok && data?.ok) {
      setStatus(data.message || "Konto zostało utworzone. Przekierowanie do logowania…", "match");
      location.assign(data.redirect || "login.php");
      return;
    }

    const fieldMap = {
      email,
      username,
      password,
      confirmation,
    };

    let firstServerInvalid = null;
    if (data?.errors && typeof data.errors === "object") {
      for (const [key, field] of Object.entries(fieldMap)) {
        const message = typeof data.errors[key] === "string" ? data.errors[key] : "";
        showFieldError(field, message);
        if (message) firstServerInvalid ??= field;
      }
    }

    setStatus(data?.message || "Nie udało się utworzyć konta. Sprawdź dane i spróbuj ponownie.", "error");
    if (firstServerInvalid) firstServerInvalid.focus();
  } catch {
    setStatus("Nie udało się połączyć z serwerem. Spróbuj ponownie.", "error");
  } finally {
    isSubmitting = false;
    submitButton.disabled = false;
  }
});

form.addEventListener("input", (event) => {
  const field = event.target;
  setStatus("", "muted");
  if (field.hasAttribute("aria-invalid")) showFieldError(field, validationMessage(field));
  if (field === password && confirmation.hasAttribute("aria-invalid")) {
    showFieldError(confirmation, validationMessage(confirmation));
  }
});

submitButton.disabled = false;
