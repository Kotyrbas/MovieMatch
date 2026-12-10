const form = document.querySelector("#login-form");
const identifier = document.querySelector("#login-identifier");
const password = document.querySelector("#login-password");
const captchaInput = document.querySelector("#captcha-code-login");
const captchaErrorEl = document.querySelector("#captcha-error-login");
const formStatus = document.querySelector("#login-status");
const submitButton = form.querySelector('button[type="submit"]');
const isPhpForm = form.dataset.phpForm === "true";
const demoLoginLink = document.getElementById("demo-login-link");

let isSubmitting = false;

if (demoLoginLink) {
  const updateDemoLink = () => {
    demoLoginLink.href = hasCompletedDemoSurvey() ? "../index.html" : "./survey.html";
  };
  updateDemoLink();
  window.addEventListener("pageshow", updateDemoLink);
  window.addEventListener("storage", updateDemoLink);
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

function showCaptchaError(message) {
  if (captchaInput) {
    showFieldError(captchaInput, message);
  } else if (captchaErrorEl) {
    captchaErrorEl.textContent = message;
    captchaErrorEl.hidden = !message;
  }
}

function validateField(field) {
  if (!field) return true;
  if (field === captchaInput) {
    const empty = !captchaInput.value.trim();
    showFieldError(captchaInput, empty ? "Przepisz 5-znakowy kod z obrazka." : "");
    return !empty;
  }
  const empty = field === identifier ? !identifier.value.trim() : password.validity.valueMissing;
  const message = field === identifier ? "Podaj e-mail lub nazwę użytkownika." : "Podaj hasło.";
  showFieldError(field, empty ? message : "");
  return !empty;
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

  const identifierIsValid = validateField(identifier);
  const passwordIsValid = validateField(password);
  const captchaIsValid = captchaInput ? validateField(captchaInput) : true;

  if (!identifierIsValid || !passwordIsValid || !captchaIsValid) {
    setStatus("Sprawdź oznaczone pola.", "error");
    if (!identifierIsValid) identifier.focus();
    else if (!passwordIsValid) password.focus();
    else if (captchaInput) captchaInput.focus();
    return;
  }

  if (!isPhpForm) {
    setStatus("Logowanie będzie dostępne po podłączeniu serwera.", "muted");
    return;
  }

  isSubmitting = true;
  submitButton.disabled = true;
  showCaptchaError("");
  setStatus("Logowanie…", "muted");

  try {
    const response = await fetch(form.getAttribute("action") || "login.php", {
      method: "POST",
      body: new FormData(form),
      headers: {
        Accept: "application/json",
        "X-Requested-With": "XMLHttpRequest",
      },
    });

    const data = await response.json().catch(() => null);

    if (response.ok && data?.ok) {
      location.assign(data.redirect || "movies.php");
      return;
    }

    if (data?.errors) {
      if (data.errors.identifier) showFieldError(identifier, data.errors.identifier);
      if (data.errors.password) showFieldError(password, data.errors.password);
      if (data.errors.captcha) showCaptchaError(data.errors.captcha);
    }

    if (data?.refresh_captcha && window.MovieMatchCaptcha) {
      window.MovieMatchCaptcha.refresh(form);
    }

    if (response.status === 401) {
      password.value = "";
    }

    setStatus(data?.message || "Nieprawidłowy login lub hasło.", "error");

    if (data?.errors?.identifier) identifier.focus();
    else if (data?.errors?.password || response.status === 401) password.focus();
    else if (data?.errors?.captcha && captchaInput) captchaInput.focus();
  } catch {
    setStatus("Nie udało się połączyć z serwerem. Spróbuj ponownie.", "error");
  } finally {
    isSubmitting = false;
    submitButton.disabled = false;
  }
});

form.addEventListener("input", (event) => {
  setStatus("", "muted");
  if (event.target.getAttribute("aria-invalid") === "true") validateField(event.target);
});

submitButton.disabled = false;
