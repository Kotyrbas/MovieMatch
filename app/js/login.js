const form = document.querySelector("#login-form");
const identifier = document.querySelector("#login-identifier");
const password = document.querySelector("#login-password");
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
  const error = document.getElementById(field.getAttribute("aria-describedby"));
  error.textContent = message;
  error.hidden = !message;
  if (message) field.setAttribute("aria-invalid", "true");
  else field.removeAttribute("aria-invalid");
}

function validateField(field) {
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

  if (!identifierIsValid || !passwordIsValid) {
    setStatus("Sprawdź oznaczone pola.", "error");
    (identifierIsValid ? password : identifier).focus();
    return;
  }

  if (!isPhpForm) {
    setStatus("Logowanie będzie dostępne po podłączeniu serwera.", "muted");
    return;
  }

  isSubmitting = true;
  submitButton.disabled = true;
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
    }

    if (response.status === 401) {
      password.value = "";
    }

    setStatus(data?.message || "Nieprawidłowy login lub hasło.", "error");

    if (data?.errors?.identifier) identifier.focus();
    else if (data?.errors?.password || response.status === 401) password.focus();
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
