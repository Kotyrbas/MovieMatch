const form = document.querySelector("#registration-form");
const email = document.querySelector("#register-email");
const username = document.querySelector("#register-username");
const password = document.querySelector("#register-password");
const confirmation = document.querySelector("#register-confirmation");
const formStatus = document.querySelector("#registration-status");
const fields = [email, username, password, confirmation];

function validationMessage(field) {
  if (field === email) {
    if (!email.value.trim()) return "Podaj adres e-mail.";
    if (email.validity.typeMismatch) return "Podaj adres e-mail w poprawnym formacie, np. adres@example.com.";
  } else if (field === username && !username.value.trim()) {
    return "Podaj nazwę użytkownika.";
  } else if (field === password && password.validity.valueMissing) {
    return "Podaj hasło.";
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

form.addEventListener("submit", (event) => {
  event.preventDefault();
  let firstInvalidField = null;

  for (const field of fields) {
    const message = validationMessage(field);
    showFieldError(field, message);
    if (message) firstInvalidField ??= field;
  }

  if (firstInvalidField) {
    formStatus.textContent = "Sprawdź oznaczone pola.";
    firstInvalidField.focus();
    return;
  }

  // Tu podłącz wysyłkę po uzgodnieniu z PHP. FormData zawiera email, username i password.
  // Po odpowiedzi pokaż błędy pól przez showFieldError, komunikat ogólny w formStatus.
  // Potwierdzenie konta i przejście do logowania dopiero po sukcesie potwierdzonym przez PHP.
  formStatus.textContent = "Formularz jest poprawny. Rejestracja będzie dostępna po podłączeniu serwera.";
});

form.addEventListener("input", (event) => {
  const field = event.target;
  formStatus.textContent = "";
  if (field.hasAttribute("aria-invalid")) showFieldError(field, validationMessage(field));
  if (field === password && confirmation.hasAttribute("aria-invalid")) {
    showFieldError(confirmation, validationMessage(confirmation));
  }
});

// Zastąp kontrolkę odnośnikiem po wdrożeniu widoku logowania.
document.querySelector("#registration-login").addEventListener("click", () => {
  formStatus.textContent = "Strona logowania będzie dostępna w kolejnym etapie.";
});

form.querySelector('button[type="submit"]').disabled = false;
