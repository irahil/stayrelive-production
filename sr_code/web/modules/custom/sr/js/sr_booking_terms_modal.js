(function ($, Drupal, once) {
  'use strict';

  Drupal.behaviors.srBookingTermsModal = {
    attach: function (context) {
      once('sr-booking-terms-modal', '#sr-terms-modal', context).forEach(function (modal) {
        var openLink = document.getElementById('sr-terms-link');
        var closeBtn = document.getElementById('sr-terms-modal-close');

        function openModal() {
          modal.hidden = false;
        }

        function closeModal() {
          modal.hidden = true;
        }

        if (openLink) {
          openLink.addEventListener('click', openModal);
        }
        if (closeBtn) {
          closeBtn.addEventListener('click', closeModal);
        }
        modal.addEventListener('click', function (e) {
          if (e.target === modal) {
            closeModal();
          }
        });
        document.addEventListener('keydown', function (e) {
          if (e.key === 'Escape' && !modal.hidden) {
            closeModal();
          }
        });
      });
    }
  };

  // Keeps the submit button disabled until the guest checks "I agree to the
  // Terms & Conditions". Skipped entirely when the button is already
  // disabled server-side (RATEGAIN_BOOKING_DISABLED) — that's a separate,
  // longer-lived kill switch the terms checkbox has no say over.
  Drupal.behaviors.srBookingTermsGate = {
    attach: function (context) {
      once('sr-booking-terms-gate', '#sr-terms-agree-checkbox', context).forEach(function (checkbox) {
        var submitBtn = document.getElementById('sr-booking-submit-btn');
        if (!submitBtn || submitBtn.disabled) {
          return;
        }

        function syncState() {
          submitBtn.disabled = !checkbox.checked;
        }

        checkbox.addEventListener('change', syncState);
        syncState();
      });
    }
  };
})(jQuery, Drupal, once);
