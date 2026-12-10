// Pre-fills the agency email and phone from the agent's own email and
// phone until the agent edits the agency fields.
(function (Drupal, once) {
  Drupal.behaviors.srAgentSignup = {
    attach: function (context) {
      once('sr-agent-signup', 'form.user-register-form', context).forEach(function (form) {
        const mail = form.querySelector('[name="mail"]');
        const code = form.querySelector('[name="field_phone_code"]');
        const phone = form.querySelector('[name="field_phone_number[0][value]"]');
        const agencyMail = form.querySelector('[name="field_agent_email_address[0][value]"]');
        const agencyPhone = form.querySelector('[name="field_agent_contact_number[0][value]"]');

        function follow(target, source) {
          if (!target) {
            return;
          }
          target.dataset.srFollow = target.value === '' || target.value === source() ? '1' : '0';
          target.addEventListener('input', function () {
            target.dataset.srFollow = '0';
          });
        }
        function copy(target, source) {
          if (target && target.dataset.srFollow === '1') {
            target.value = source();
          }
        }

        const mailValue = function () { return mail ? mail.value.trim() : ''; };
        const phoneValue = function () {
          const digits = (code && code.value && code.value !== '_none') ? code.value.replace(/\D/g, '') : '';
          const number = phone ? phone.value.replace(/[\s\-().]/g, '').replace(/^0+/, '') : '';
          return digits && number ? '+' + digits + number : '';
        };

        follow(agencyMail, mailValue);
        follow(agencyPhone, phoneValue);
        [mail].forEach(function (el) {
          if (el) { el.addEventListener('input', function () { copy(agencyMail, mailValue); }); }
        });
        [code, phone].forEach(function (el) {
          if (el) {
            el.addEventListener('input', function () { copy(agencyPhone, phoneValue); });
            el.addEventListener('change', function () { copy(agencyPhone, phoneValue); });
          }
        });
      });
    }
  };
})(Drupal, once);
