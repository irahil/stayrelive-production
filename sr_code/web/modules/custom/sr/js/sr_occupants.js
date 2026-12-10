// Keep in step with Rategain::MAX_CHILDREN_PER_ROOM and MAX_CHILD_AGE.
const SR_MAX_CHILDREN_PER_ROOM = 3;
const SR_MAX_CHILD_AGE = 12;

function fn_occupants (name, type) {
  const inputField = document.getElementById('edit-'+name);

  const currentValue = Number(inputField.value) || 0;
  const nextValue = type == '-' ? currentValue - 1 : currentValue + 1;

  // Each room takes up to 3 children and needs at least 1 adult, so the
  // kids count can never pass 3 per adult.
  const adultField = document.getElementById('edit-adult');
  const kidField = document.getElementById('edit-kid');
  const adults = name === 'adult' ? nextValue : (Number(adultField && adultField.value) || 1);
  const kids = name === 'kid' ? nextValue : (Number(kidField && kidField.value) || 0);
  if (nextValue > currentValue || name === 'adult') {
    if (kids > Math.max(1, adults) * SR_MAX_CHILDREN_PER_ROOM) {
      showOccupantsNote('Each room allows up to ' + SR_MAX_CHILDREN_PER_ROOM + ' children and needs at least 1 adult.', name === 'kid');
      return;
    }
  }

  inputField.value = nextValue;

  if (inputField.value < 0) {
    inputField.value = 0;
  }

  if (name === 'kid') {
    syncChildAgePanel();
  }
}

// Shows a short limit message: at the top of the open child-ages panel, or
// under the kids counter (the header covers the space above it on the
// listing and detail pages).
function showOccupantsNote (message, inPanel) {
  const kidField = document.getElementById('edit-kid');
  const kidsBox = kidField && kidField.closest('.add-kids');
  const panel = document.getElementById('child-ages-panel');
  if (!kidsBox) {
    return;
  }
  const oldNote = document.getElementById('occupants-limit-note');
  if (oldNote) {
    clearTimeout(oldNote.hideTimer);
    oldNote.remove();
  }
  const note = document.createElement('p');
  note.id = 'occupants-limit-note';
  note.className = 'occupants-limit-note';
  note.setAttribute('role', 'status');
  note.textContent = message;
  if (inPanel && panel && panel.classList.contains('open')) {
    note.style.cssText = 'margin:0 0 8px;font-size:12px;font-weight:600;color:#c0392b;';
    panel.prepend(note);
  } else {
    note.style.cssText = 'position:absolute;top:100%;right:0;margin:6px 0 0;padding:4px 8px;white-space:nowrap;font-size:12px;color:#fff;background:#192452;border-radius:6px;z-index:20;';
    kidsBox.style.position = 'relative';
    kidsBox.appendChild(note);
  }
  note.hideTimer = setTimeout(function () { note.remove(); }, 4000);
}

// Renders one "age" dropdown per child in #child-ages-panel, matching the
// current Kids Count — RateGain prices children by age, and previously
// every child was silently sent as a hardcoded age 5 with no way for the
// user to say otherwise.
function syncChildAgePanel () {
  const kidField = document.getElementById('edit-kid');
  const panel = document.getElementById('child-ages-panel');
  if (!kidField || !panel) {
    return;
  }

  const count = Math.max(0, Number(kidField.value) || 0);
  const existingValues = Array.from(panel.querySelectorAll('select')).map((select) => select.value);
  const prefill = (typeof window.srChildAges !== 'undefined' && window.srChildAges.length) ? window.srChildAges : existingValues;

  panel.innerHTML = '';

  if (count === 0) {
    panel.classList.remove('open');
    return;
  }
  panel.classList.add('open');

  for (let i = 0; i < count; i++) {
    const row = document.createElement('div');
    row.className = 'child-age-row';

    const label = document.createElement('label');
    label.textContent = 'Child ' + (i + 1) + ' age';

    const select = document.createElement('select');
    select.name = 'child_age[]';
    select.className = 'form-select form-element form-element--type-select';

    const placeholder = document.createElement('option');
    placeholder.value = '';
    placeholder.textContent = 'Select age';
    select.appendChild(placeholder);

    for (let age = 0; age <= SR_MAX_CHILD_AGE; age++) {
      const option = document.createElement('option');
      option.value = String(age);
      option.textContent = age === 0 ? 'Under 1 year' : age + (age === 1 ? ' year' : ' years');
      select.appendChild(option);
    }

    const savedValue = prefill[i];
    if (savedValue !== undefined && savedValue !== '' && savedValue !== null) {
      select.value = String(savedValue);
    }

    row.appendChild(label);
    row.appendChild(select);
    panel.appendChild(row);
  }
}

document.addEventListener('DOMContentLoaded', syncChildAgePanel);

// Close the child-ages panel on an outside click — it otherwise stays open
// indefinitely once kids > 0, covering the rest of the search form/results.
document.addEventListener('click', function (event) {
  const panel = document.getElementById('child-ages-panel');
  if (!panel || !panel.classList.contains('open')) {
    return;
  }
  if (!event.target.closest('.add-kids')) {
    panel.classList.remove('open');
  }
});

// Typed counts skip fn_occupants(), so apply the same limit on change.
document.addEventListener('change', function (event) {
  if (!event.target.matches('#edit-adult, #edit-kid')) {
    return;
  }
  const adultField = document.getElementById('edit-adult');
  const kidField = document.getElementById('edit-kid');
  if (!adultField || !kidField) {
    return;
  }
  const maxKids = Math.max(1, Number(adultField.value) || 1) * SR_MAX_CHILDREN_PER_ROOM;
  if ((Number(kidField.value) || 0) > maxKids) {
    kidField.value = maxKids;
    showOccupantsNote('Each room allows up to ' + SR_MAX_CHILDREN_PER_ROOM + ' children and needs at least 1 adult.');
  }
  syncChildAgePanel();
});

// A search with children needs every child's age: RateGain prices children
// by age. Capture phase, so the search loader never shows for a blocked submit.
document.addEventListener('submit', function (event) {
  const panel = document.getElementById('child-ages-panel');
  if (!panel || !event.target.contains(panel)) {
    return;
  }
  const missing = Array.from(panel.querySelectorAll('select')).find((select) => select.value === '');
  if (!missing) {
    return;
  }
  event.preventDefault();
  event.stopPropagation();
  panel.classList.add('open');
  missing.focus();
  showOccupantsNote('Please select an age for each child.', true);
}, true);
