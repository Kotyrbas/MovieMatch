const registerTr = typeof window.mmTr === "function" ? window.mmTr : (pl) => pl;
const form = document.querySelector("#registration-form");
const email = document.querySelector("#register-email");
const username = document.querySelector("#register-username");
const password = document.querySelector("#register-password");
const confirmation = document.querySelector("#register-confirmation");
const captchaInput = document.querySelector("#captcha-code-register");
const captchaErrorEl = document.querySelector("#captcha-error-register");
const formStatus = document.querySelector("#registration-status");
const submitButton = form.querySelector('button[type="submit"]');
const fields = captchaInput ? [email, username, password, confirmation, captchaInput] : [email, username, password, confirmation];
const isPhpForm = form.dataset.phpForm === "true";

let isSubmitting = false;

const BLOCKED_EMAIL_DOMAINS = new Set([
  "10minutemail.com", "10minutemail.net", "10minutemail.pl",
  "tempmail.com", "temp-mail.org", "temp-mail.io",
  "guerrillamail.com", "sharklasers.com", "mailinator.com",
  "yopmail.com", "trashmail.com", "throwawaymail.com",
  "koszmail.pl", "jednorazowymail.pl", "tymczasowymail.pl",
  "getnada.com", "maildrop.cc", "fakeinbox.com",
  "example.com", "example.org", "example.net", "test.com", "test.pl", "fake.com",
]);

function validationMessage(field) {
  if (field === email) {
    const trimmedEmail = email.value.trim().toLowerCase();
    if (!trimmedEmail) return registerTr("Podaj adres e-mail.", "Enter your email address.");
    if (email.validity.typeMismatch) {
      return registerTr(
        "Podaj adres e-mail w poprawnym formacie, np. adres@example.com.",
        "Enter a valid email address, e.g. name@example.com.",
      );
    }
    const at = trimmedEmail.lastIndexOf("@");
    if (isPhpForm && at !== -1) {
      const domain = trimmedEmail.slice(at + 1);
      if (BLOCKED_EMAIL_DOMAINS.has(domain) || /(10minutemail|tempmail|temp-mail|guerrillamail|mailinator|yopmail|trashmail|koszmail)/.test(domain)) {
        return registerTr(
          "Tymczasowe i testowe adresy e-mail nie są dozwolone. Podaj swoją prawdziwą skrzynkę.",
          "Disposable and test email addresses are not allowed. Please use your real inbox.",
        );
      }
    }
  } else if (field === username) {
    const trimmed = username.value.trim();
    if (!trimmed) return registerTr("Podaj nazwę użytkownika.", "Enter a username.");
    if (isPhpForm && (trimmed.length < 3 || trimmed.length > 50)) {
      return registerTr("Nazwa użytkownika musi mieć od 3 do 50 znaków.", "Username must be between 3 and 50 characters.");
    }
    if (isPhpForm && !/^[a-zA-Z0-9._-]+$/.test(trimmed)) {
      return registerTr(
        "Nazwa użytkownika może zawierać tylko litery, cyfry oraz znaki . _ -",
        "Username may only contain letters, digits, and . _ - characters.",
      );
    }
  } else if (field === password) {
    if (password.validity.valueMissing) return registerTr("Podaj hasło.", "Enter a password.");
    if (isPhpForm && window.MovieMatchPasswordPolicy) {
      return window.MovieMatchPasswordPolicy.errorMessage(password.value, registerTr("Podaj hasło.", "Enter a password."));
    }
    if (isPhpForm && password.value.length < 10) {
      return registerTr("Hasło nie spełnia wymagań bezpieczeństwa.", "Password does not meet security requirements.");
    }
  } else if (field === confirmation) {
    if (confirmation.validity.valueMissing) return registerTr("Powtórz hasło.", "Confirm your password.");
    if (confirmation.value !== password.value) return registerTr("Hasła muszą być identyczne.", "Passwords must match.");
  } else if (field === captchaInput) {
    if (!captchaInput.value.trim()) {
      return registerTr("Przepisz 5-znakowy kod z obrazka.", "Enter the 5-character code from the image.");
    }
  }

  return "";
}

function showFieldError(field, message) {
  if (!field) return;
  const error = document.getElementById(field.getAttribute("aria-describedby"));
  if (error) {
    error.textContent = message;
    error.hidden = !message;
  }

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
    setStatus(registerTr("Sprawdź oznaczone pola.", "Please check the highlighted fields."), "error");
    firstInvalidField.focus();
    return;
  }

  if (!isPhpForm) {
    setStatus(
      registerTr(
        "Formularz jest poprawny. Rejestracja będzie dostępna po podłączeniu serwera.",
        "The form is valid. Registration will be available once the server is connected.",
      ),
      "muted",
    );
    return;
  }

  isSubmitting = true;
  submitButton.disabled = true;
  setStatus(registerTr("Tworzenie konta…", "Creating account…"), "muted");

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
      setStatus(
        data.message || registerTr("Konto zostało utworzone. Przekierowanie do logowania…", "Account created. Redirecting to sign in…"),
        "match",
      );
      location.assign(data.redirect || "login.php");
      return;
    }

    const fieldMap = {
      email,
      username,
      password,
      confirmation,
      captcha: captchaInput,
    };

    let firstServerInvalid = null;
    if (data?.errors && typeof data.errors === "object") {
      for (const [key, field] of Object.entries(fieldMap)) {
        const message = typeof data.errors[key] === "string" ? data.errors[key] : "";
        if (field) {
          showFieldError(field, message);
          if (message) firstServerInvalid ??= field;
        } else if (key === "captcha" && captchaErrorEl) {
          captchaErrorEl.textContent = message;
          captchaErrorEl.hidden = !message;
        }
      }
    }

    if (data?.refresh_captcha && window.MovieMatchCaptcha) {
      window.MovieMatchCaptcha.refresh(form);
    }

    setStatus(
      data?.message || registerTr("Nie udało się utworzyć konta. Sprawdź dane i spróbuj ponownie.", "Could not create account. Check your details and try again."),
      "error",
    );
    if (firstServerInvalid) firstServerInvalid.focus();
  } catch {
    setStatus(
      registerTr("Nie udało się połączyć z serwerem. Spróbuj ponownie.", "Could not connect to the server. Please try again."),
      "error",
    );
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
