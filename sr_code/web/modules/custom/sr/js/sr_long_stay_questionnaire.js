/**
 * @file
 * Long-stay questionnaire: steps, validation, draft saving and submission.
 */
(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.srLongStayQuestionnaire = {
    attach: function (context) {
      once('sr-long-stay-questionnaire', '.lsq', context).forEach(init);
    }
  };

  function init(root) {
    const SAVE_URL = root.dataset.saveUrl;
    const TOTAL_STEPS = 7;
    const STORAGE_KEY = 'corphousing_long_stay_draft_v2';
    const stepTitles = ['Basic Details', 'Location Details', 'Stay Requirements', 'Property Preference', 'Budget', 'Dining Preferences & Wrap-Up', 'Review'];
    const sectionByStep = {1: 'Basic Details', 2: 'Location Details', 3: 'Stay Requirements', 4: 'Property Preference', 5: 'Budget', 6: 'Dining Preferences & Wrap-Up'};
    let currentStep = 1;

    const $ = function (sel) { return root.querySelector(sel); };
    const form = $('#reqForm');
    const steps = Array.from(root.querySelectorAll('.step'));
    const stepsTrack = $('#stepsTrack');
    const stepCaptionLeft = $('#stepCaptionLeft');
    const stepCaptionRight = $('#stepCaptionRight');
    const submitBtn = $('#submitBtn');
    const formFailReview = $('#formFailReview');
    const moveInDate = $('#moveInDate');

    function localToday() {
      const d = new Date();
      d.setMinutes(d.getMinutes() - d.getTimezoneOffset());
      return d.toISOString().split('T')[0];
    }
    moveInDate.min = localToday();

    const budgetCurrency = $('#budgetCurrency');
    const budgetCurrencyOther = $('#budgetCurrencyOther');
    function updateOtherCurrency() {
      const showOther = budgetCurrency.value === 'Others';
      budgetCurrencyOther.hidden = !showOther;
      budgetCurrencyOther.required = showOther;
      if (!showOther) {
        budgetCurrencyOther.value = '';
      }
    }
    budgetCurrency.addEventListener('change', updateOtherCurrency);

    // Clicking anywhere on an option card selects its radio button.
    root.querySelectorAll('.option').forEach(function (card) {
      card.addEventListener('click', function (event) {
        if (event.target.closest('input,label')) {
          return;
        }
        const radio = card.querySelector('input[type="radio"]');
        if (radio) {
          radio.checked = true;
          radio.dispatchEvent(new Event('change', {bubbles: true}));
        }
      });
    });

    for (let i = 1; i <= TOTAL_STEPS; i++) {
      const seg = document.createElement('div');
      seg.className = 'step-seg';
      seg.innerHTML = '<div class="fill"></div>';
      stepsTrack.appendChild(seg);
    }
    const segEls = Array.from(stepsTrack.children);

    function scrollToTop() {
      const top = root.getBoundingClientRect().top + window.scrollY - 100;
      window.scrollTo({top: Math.max(top, 0), behavior: 'smooth'});
    }

    function renderProgress() {
      segEls.forEach(function (seg, idx) {
        const n = idx + 1;
        seg.classList.toggle('done', n < currentStep);
        seg.classList.toggle('active', n === currentStep);
      });
      stepCaptionLeft.textContent = stepTitles[currentStep - 1];
      stepCaptionRight.textContent = currentStep === TOTAL_STEPS ? 'Review' : 'Step ' + currentStep + ' of 6';
    }

    function showStep(n) {
      steps.forEach(function (s) { s.classList.toggle('active', parseInt(s.dataset.step, 10) === n); });
      currentStep = n;
      renderProgress();
      scrollToTop();
    }

    function phoneValid(value) {
      const v = value.trim();
      if (!/^[+()\d\s.-]+$/.test(v)) {
        return false;
      }
      const digits = v.replace(/\D/g, '');
      return digits.length >= 7 && digits.length <= 15;
    }

    function isAnswered(q) {
      const inputs = Array.from(q.querySelectorAll('input,textarea,select')).filter(function (i) { return !i.hidden; });
      const choices = inputs.filter(function (i) { return i.type === 'radio' || i.type === 'checkbox'; });
      const texts = inputs.filter(function (i) { return i.type !== 'radio' && i.type !== 'checkbox'; });
      if (texts.length) {
        return texts.every(function (i) {
          if (!i.value || !i.value.trim()) {
            return false;
          }
          if (i.type === 'email' || i.type === 'url' || i.type === 'number') {
            return i.checkValidity();
          }
          if (i.name === 'enquirer_phone') {
            return phoneValid(i.value);
          }
          if (i.name === 'move_in_date') {
            return i.value >= localToday();
          }
          return true;
        });
      }
      return choices.some(function (i) { return i.checked; });
    }

    function setSpecificError(q) {
      const err = q.querySelector('.error-text');
      if (!err) {
        return;
      }
      const phone = q.querySelector('[name="enquirer_phone"]');
      const email = q.querySelector('[name="enquirer_email"]');
      const date = q.querySelector('[name="move_in_date"]');
      if (phone && phone.value && !phoneValid(phone.value)) {
        err.textContent = 'Please enter a valid phone number (7 to 15 digits).';
      }
      else if (email && email.value && !email.checkValidity()) {
        err.textContent = 'Please enter a valid email address.';
      }
      else if (date && date.value && date.value < localToday()) {
        err.textContent = 'Move-in date cannot be in the past.';
      }
    }

    function validateStep(step) {
      let first = null;
      step.querySelectorAll('.q[data-required="true"], .q[data-validate="true"]').forEach(function (q) {
        // Optional questions are checked only when something was entered.
        const optional = q.dataset.required !== 'true';
        const ok = optional ? Array.from(q.querySelectorAll('input')).every(function (i) { return !i.value || i.checkValidity(); }) : isAnswered(q);
        q.classList.toggle('invalid', !ok);
        if (!ok) {
          setSpecificError(q);
          if (!first) {
            first = q;
          }
        }
      });
      return first;
    }

    function saveDraft() {
      try {
        const data = {};
        new FormData(form).forEach(function (v, k) { data[k] = v; });
        localStorage.setItem(STORAGE_KEY, JSON.stringify(data));
      }
      catch (e) {}
    }

    function restoreDraft() {
      try {
        const raw = localStorage.getItem(STORAGE_KEY);
        if (!raw) {
          return;
        }
        const data = JSON.parse(raw);
        Object.entries(data).forEach(function (entry) {
          form.querySelectorAll('[name="' + CSS.escape(entry[0]) + '"]').forEach(function (el) {
            if (el.type === 'radio' || el.type === 'checkbox') {
              el.checked = el.value === entry[1];
            }
            else {
              el.value = entry[1];
            }
          });
        });
      }
      catch (e) {}
    }

    let saveTimer;
    form.addEventListener('input', function (e) {
      const q = e.target.closest('.q');
      if (q && q.classList.contains('invalid') && isAnswered(q)) {
        q.classList.remove('invalid');
      }
      clearTimeout(saveTimer);
      saveTimer = setTimeout(saveDraft, 150);
    });
    form.addEventListener('change', saveDraft);

    function focusFirst(first) {
      first.scrollIntoView({behavior: 'smooth', block: 'center'});
    }

    root.querySelectorAll('[data-next]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        const first = validateStep(steps[currentStep - 1]);
        if (first) {
          focusFirst(first);
          return;
        }
        showStep(currentStep + 1);
      });
    });
    root.querySelectorAll('[data-back]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        if (currentStep > 1) {
          showStep(currentStep - 1);
        }
      });
    });

    function fieldLabel(el) {
      const q = el.closest('.q');
      if (el.dataset.label) {
        return el.dataset.label;
      }
      return q ? q.querySelector('.q-title').textContent.replace('*', '').replace('(Optional)', '').trim() : el.name;
    }

    function buildReview() {
      const list = $('#reviewList');
      list.innerHTML = '';
      for (let n = 1; n <= 6; n++) {
        const section = document.createElement('div');
        section.className = 'review-section';
        const heading = document.createElement('h2');
        heading.textContent = sectionByStep[n];
        section.appendChild(heading);
        const seen = new Set();
        steps[n - 1].querySelectorAll('input[name],textarea[name],select[name]').forEach(function (el) {
          if (el.hidden || seen.has(el.name)) {
            return;
          }
          seen.add(el.name);
          let value = 'Not provided';
          if (el.type === 'radio' || el.type === 'checkbox') {
            const checked = form.querySelector('[name="' + CSS.escape(el.name) + '"]:checked');
            if (checked) {
              value = checked.value;
            }
          }
          else if (el.value.trim()) {
            value = el.value.trim();
          }
          if (el.type === 'date' && el.value) {
            const parts = el.value.split('-');
            value = parts[2] + '/' + parts[1] + '/' + parts[0];
          }
          const item = document.createElement('div');
          item.className = 'review-item';
          const label = document.createElement('span');
          label.className = 'review-label';
          label.textContent = fieldLabel(el);
          const val = document.createElement('span');
          val.className = 'review-value';
          val.textContent = value;
          item.append(label, val);
          section.appendChild(item);
        });
        list.appendChild(section);
      }
    }

    $('#reviewBtn').addEventListener('click', function () {
      const first = validateStep(steps[5]);
      if (first) {
        focusFirst(first);
        return;
      }
      saveDraft();
      buildReview();
      showStep(7);
    });
    $('#editBtn').addEventListener('click', function () { showStep(6); });

    form.addEventListener('submit', async function (e) {
      e.preventDefault();
      formFailReview.classList.remove('show');
      for (let n = 1; n <= 6; n++) {
        const first = validateStep(steps[n - 1]);
        if (first) {
          showStep(n);
          setTimeout(function () { focusFirst(first); }, 100);
          return;
        }
      }
      submitBtn.disabled = true;
      submitBtn.textContent = 'Sending…';
      try {
        // Saved on the site (admin: Long Stay Enquiries), which also sends the
        // team notification and the enquirer's confirmation email.
        const res = await fetch(SAVE_URL, {method: 'POST', body: new FormData(form), headers: {Accept: 'application/json'}});
        if (!res.ok) {
          throw new Error('Request failed');
        }
        try { localStorage.removeItem(STORAGE_KEY); } catch (err) {}
        form.reset();
        updateOtherCurrency();
        $('#formPage').style.display = 'none';
        $('.lsq-topbar').style.display = 'none';
        $('#successScreen').classList.add('show');
        scrollToTop();
      }
      catch (err) {
        formFailReview.classList.add('show');
        submitBtn.disabled = false;
        submitBtn.textContent = 'Submit Requirement →';
      }
    });

    restoreDraft();
    updateOtherCurrency();
    renderProgress();
  }
})(Drupal, once);
