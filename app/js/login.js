const form = document.querySelector("#login-form");
const identifier = document.querySelector("#login-identifier");
const password = document.querySelector("#login-password");
const formStatus = document.querySelector("#login-status");

function validateField(field) {
  const empty = field === identifier ? !identifier.value.trim() : password.validity.valueMissing;
  const message = field === identifier ? "Podaj e-mail lub nazwę użytkownika." : "Podaj hasło.";
  const error = document.getElementById(field.getAttribute("aria-describedby"));

  error.textContent = empty ? message : "";
  error.hidden = !empty;
  if (empty) field.setAttribute("aria-invalid", "true");
  else field.removeAttribute("aria-invalid");

  return !empty;
}

form.addEventListener("submit", (event) => {
  event.preventDefault();
  const identifierIsValid = validateField(identifier);
  const passwordIsValid = validateField(password);

  if (!identifierIsValid || !passwordIsValid) {
    formStatus.textContent = "Sprawdź oznaczone pola.";
    (identifierIsValid ? password : identifier).focus();
    return;
  }

  // Tu uzgodnij wysyłkę pól login_lub_email i password do PHP. Wyświetl odpowiedź w formStatus.
  // Przy odrzuceniu danych pokaż „Nieprawidłowy login lub hasło”.
  formStatus.textContent = "Logowanie będzie dostępne po podłączeniu serwera.";
});

form.addEventListener("input", (event) => {
  formStatus.textContent = "";
  if (event.target.getAttribute("aria-invalid") === "true") validateField(event.target);
});

form.querySelector('button[type="submit"]').disabled = false;

