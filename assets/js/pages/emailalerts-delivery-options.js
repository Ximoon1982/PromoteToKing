(() => {
  'use strict';
  for (const section of document.querySelectorAll('[data-pra-delivery-options]')) {
    const inputs = Array.from(section.querySelectorAll('input[type="range"]'));
    const summary = section.querySelector('[data-pra-delivery-summary]');
    const update = () => {
      for (const input of inputs) {
        const label = `${input.value} ${input.dataset.praUnit}`;
        input.setAttribute('aria-valuetext', label);
        input.closest('label').querySelector('[data-pra-delivery-value]').textContent = label;
      }
      if (summary) summary.textContent = `Up to ${inputs[0].value} matches · ${inputs[1].value} days`;
    };
    for (const input of inputs) input.addEventListener('input', update);
    update();
  }
})();
