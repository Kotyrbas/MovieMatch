(() => {
  for (const input of document.querySelectorAll('input[data-code-format="xxxx-xxxx"]')) {
    input.addEventListener("input", () => {
      const clean = input.value.toUpperCase().replace(/[^A-Z0-9]/g, "").slice(0, 8);
      input.value = clean.length > 4 ? `${clean.slice(0, 4)}-${clean.slice(4)}` : clean;
    });
  }

  const identifierInput = document.querySelector("#verify-identifier");
  const resendMirror = document.querySelector("#resend-identifier-mirror");
  if (identifierInput && resendMirror) {
    identifierInput.addEventListener("input", () => {
      resendMirror.value = identifierInput.value.trim();
    });
  }
})();
