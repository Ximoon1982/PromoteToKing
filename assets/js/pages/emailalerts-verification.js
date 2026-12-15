(() => {
  'use strict';
  const field = document.getElementById('praVerificationCode');
  const match = /^#verify=([a-f0-9]{64})$/.exec(location.hash);
  if (!field || !match) return;
  field.value = match[1];
  history.replaceState(null, '', location.pathname + location.search);
  field.focus();
})();
