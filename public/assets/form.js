// Copyright (C) 2026 Rózsár Gábor – Kernel Pánik YouTube csatorna
// SPDX-License-Identifier: GPL-2.0-only
// Password visibility toggles; no external JavaScript dependencies.
document.addEventListener('click', function(event) {
  const button = event.target.closest('button[data-password-toggle]');
  if (!button) return;
  const input = document.getElementById(button.getAttribute('data-password-toggle'));
  if (!input) return;
  const visible = input.type === 'password';
  input.type = visible ? 'text' : 'password';
  button.setAttribute('aria-pressed', visible ? 'true' : 'false');
  button.setAttribute('aria-label', visible ? 'Jelszó elrejtése' : 'Jelszó megjelenítése');
  button.classList.toggle('visible', visible);
  button.title = visible ? 'Jelszó elrejtése' : 'Jelszó megjelenítése';
});
