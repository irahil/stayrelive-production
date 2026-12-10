(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.srBookingForm = {
    attach: function (context) {
      // Inline email check: shown once the guest leaves the field, cleared
      // as soon as the address becomes valid.
      once('sr-booking-email', '.guest-info input[type="email"]', context).forEach(function (input) {
        var error = document.createElement('p');
        error.className = 'guest-field-error';
        error.innerHTML = '<i class="fa-solid fa-circle-xmark" aria-hidden="true"></i> ' + Drupal.t('Please enter a valid email address');
        error.hidden = true;
        input.insertAdjacentElement('afterend', error);

        function check(showError) {
          var invalid = input.value !== '' && !input.checkValidity();
          input.classList.toggle('is-invalid', invalid && showError);
          error.hidden = !(invalid && showError);
        }

        input.addEventListener('blur', function () { check(true); });
        input.addEventListener('input', function () {
          if (!error.hidden) {
            check(true);
          }
        });
      });

      once('sr-booking-char-count', '.guest-field-full', context).forEach(function (wrapper) {
        var textarea = wrapper.querySelector('textarea');
        var counter = wrapper.querySelector('.sr-char-counter');
        if (!textarea || !counter) {
          return;
        }
        // Sit the counter inside the box, in its bottom-right corner.
        textarea.parentNode.classList.add('sr-char-count-wrap');
        textarea.parentNode.appendChild(counter);
        var max = textarea.getAttribute('maxlength') || 500;
        function update() {
          counter.textContent = textarea.value.length + '/' + max;
        }
        textarea.addEventListener('input', update);
        update();
      });

      // Back returns to the room list the guest came from, keeping their
      // search; the link's own href is the fallback for a direct visit.
      once('sr-booking-back', '[data-sr-back]', context).forEach(function (link) {
        link.addEventListener('click', function (event) {
          if (document.referrer && window.history.length > 1) {
            event.preventDefault();
            window.history.back();
          }
        });
      });
    }
  };
})(Drupal, once);
