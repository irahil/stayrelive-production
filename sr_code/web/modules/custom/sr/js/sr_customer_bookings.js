(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.srCustomerBookings = {
    attach: function (context) {
      once('sr-mybookings', '[data-sr-mybookings]', context).forEach(function (root) {
        var tabs = root.querySelectorAll('.sr-mybookings__tab');
        var cards = root.querySelectorAll('.sr-booking-card');
        var empties = root.querySelectorAll('[data-empty]');
        var pager = root.querySelector('.sr-mybookings__pager');
        var perPage = 10;

        function renderPager(key, page, pages) {
          pager.innerHTML = '';
          pager.hidden = pages < 2;
          if (pages < 2) {
            return;
          }
          function addButton(label, target, extraClass, disabled) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'sr-mybookings__page' + (extraClass ? ' ' + extraClass : '');
            button.textContent = label;
            button.disabled = disabled;
            button.addEventListener('click', function () {
              show(key, target);
              root.scrollIntoView({behavior: 'smooth', block: 'start'});
            });
            pager.appendChild(button);
          }
          addButton(Drupal.t('Previous'), page - 1, 'sr-mybookings__page--nav', page === 1);
          for (var i = 1; i <= pages; i++) {
            addButton(String(i), i, i === page ? 'is-active' : '', false);
          }
          addButton(Drupal.t('Next'), page + 1, 'sr-mybookings__page--nav', page === pages);
        }

        function show(key, page) {
          var matches = [];
          tabs.forEach(function (tab) {
            var active = tab.dataset.tab === key;
            tab.classList.toggle('is-active', active);
            tab.setAttribute('aria-selected', active ? 'true' : 'false');
          });
          cards.forEach(function (card) {
            card.hidden = true;
            if (key === 'all' || card.dataset.tab === key) {
              matches.push(card);
            }
          });
          var pages = Math.max(1, Math.ceil(matches.length / perPage));
          page = Math.min(Math.max(page || 1, 1), pages);
          matches.slice((page - 1) * perPage, page * perPage).forEach(function (card) {
            card.hidden = false;
          });
          empties.forEach(function (empty) {
            empty.hidden = empty.dataset.empty !== key || matches.length > 0;
          });
          renderPager(key, page, pages);
        }

        tabs.forEach(function (tab) {
          tab.addEventListener('click', function () {
            show(tab.dataset.tab, 1);
          });
        });

        // Booking details popup. Bootstrap needs it as a direct child of
        // <body> so the page layout cannot clip it or cover the backdrop.
        var modalEl = root.querySelector('#sr-booking-detail-modal');
        var modal = null;

        // Set up on first use: the theme's Bootstrap script can load after
        // this behaviour runs, so it may not exist yet at attach time.
        function getModal() {
          if (modal || !modalEl || !window.bootstrap || !window.bootstrap.Modal) {
            return modal;
          }
          document.body.appendChild(modalEl);
          modalEl.addEventListener('click', function (event) {
            var button = event.target.closest('[data-sr-copy]');
            if (!button || !navigator.clipboard) {
              return;
            }
            navigator.clipboard.writeText(button.dataset.srCopy).then(function () {
              var icon = button.querySelector('i');
              icon.className = 'bi bi-check2';
              button.setAttribute('aria-label', Drupal.t('Copied'));
              setTimeout(function () {
                icon.className = 'bi bi-clipboard';
              }, 1500);
            });
          });
          modal = window.bootstrap.Modal.getOrCreateInstance(modalEl);
          modalEl.addEventListener('hidden.bs.modal', function () {
            setBookingParam(null);
          });
          modalEl.addEventListener('click', cancelClick);
          return modal;
        }

        // Keeps ?booking=<id> in the address while a popup is open, so the
        // link can be shared or bookmarked and reopens the same booking.
        function setBookingParam(id) {
          var url = new URL(window.location.href);
          if (id) {
            url.searchParams.set('booking', id);
          }
          else {
            url.searchParams.delete('booking');
          }
          window.history.replaceState(null, '', url.toString());
        }

        function openDetail(card) {
          var source = card.querySelector('.sr-booking-card__detail');
          if (!getModal() || !source) {
            return;
          }
          var parts = source.content.cloneNode(true);
          [['header', '.sr-detail__header-slot'], ['body', '.modal-body'], ['footer', '.modal-footer']].forEach(function (slot) {
            var target = modalEl.querySelector(slot[1]);
            var part = parts.querySelector('[data-sr-detail-part="' + slot[0] + '"]');
            target.innerHTML = '';
            if (part) {
              target.appendChild(part);
            }
          });
          setBookingParam(card.dataset.booking);
          modal.show();
        }

        root.addEventListener('click', function (event) {
          var button = event.target.closest('[data-sr-detail]');
          if (button) {
            openDetail(button.closest('.sr-booking-card'));
          }
        });

        // Cancel booking in the popup: loads the cancellation form from the
        // cancel page (same charge, reason, checks and emails) and posts it
        // as usual; ?destination brings the user back to this list. Without
        // the popup the link opens the cancel page itself.
        function setSlots(header, body, footer) {
          modalEl.querySelector('.sr-detail__header-slot').innerHTML = header;
          modalEl.querySelector('.modal-body').innerHTML = body;
          modalEl.querySelector('.modal-footer').innerHTML = footer;
        }

        function openCancel(link) {
          var card = link.closest('.sr-booking-card') || root.querySelector('.sr-booking-card[data-booking="' + CSS.escape(new URL(window.location.href).searchParams.get('booking') || '') + '"]');
          var title = card ? card.querySelector('.sr-booking-card__title').textContent.trim() : '';
          var heading = '<div class="sr-detail__heading"><h5 class="modal-title" id="sr-booking-detail-title">' + Drupal.t('Cancel booking') + '</h5>'
            + (title ? '<p class="sr-detail__location">' + Drupal.checkPlain(title) + '</p>' : '') + '</div>';
          setSlots(heading, '<p class="sr-detail__loading" role="status">' + Drupal.t('Loading cancellation details...') + '</p>', '');
          modal.show();

          fetch(link.href, {credentials: 'same-origin'})
            .then(function (response) {
              if (!response.ok) {
                throw new Error(response.status);
              }
              return response.text();
            })
            .then(function (html) {
              var doc = new DOMParser().parseFromString(html, 'text/html');
              var form = doc.querySelector('form.sr-cancel-form');
              if (!form) {
                throw new Error('form');
              }
              var action = new URL(form.getAttribute('action') || link.href, window.location.href);
              action.searchParams.set('destination', window.location.pathname);
              form.setAttribute('action', action.pathname + action.search);
              var body = modalEl.querySelector('.modal-body');
              body.innerHTML = '';
              body.appendChild(document.importNode(form, true));

              var keep = body.querySelector('#edit-cancel');
              if (keep) {
                keep.addEventListener('click', function (event) {
                  event.preventDefault();
                  modal.hide();
                });
              }
              body.querySelector('form').addEventListener('submit', function (event) {
                var submit = event.target.querySelector('[type="submit"]');
                if (submit) {
                  // After the browser has read the button for the POST.
                  setTimeout(function () {
                    submit.disabled = true;
                    submit.value = Drupal.t('Cancelling...');
                  }, 0);
                }
              });
            })
            .catch(function () {
              window.location.href = link.href;
            });
        }

        function cancelClick(event) {
          var link = event.target.closest('[data-sr-cancel]');
          if (!link) {
            return;
          }
          if (!getModal()) {
            return;
          }
          event.preventDefault();
          var menu = link.closest('.sr-manage');
          if (menu) {
            menu.open = false;
          }
          openCancel(link);
        }
        root.addEventListener('click', cancelClick);

        // Close an open Manage menu when another opens or the user clicks
        // elsewhere on the page.
        var menus = root.querySelectorAll('.sr-manage');
        menus.forEach(function (menu) {
          menu.addEventListener('toggle', function () {
            if (menu.open) {
              menus.forEach(function (other) {
                if (other !== menu) {
                  other.open = false;
                }
              });
            }
          });
        });
        document.addEventListener('click', function (event) {
          menus.forEach(function (menu) {
            if (menu.open && !menu.contains(event.target)) {
              menu.open = false;
            }
          });
        });

        show('upcoming', 1);

        // Opened from a link such as ?booking=260: show that booking's group
        // and page, then its popup.
        var requested = new URL(window.location.href).searchParams.get('booking');
        var target = requested ? root.querySelector('.sr-booking-card[data-booking="' + CSS.escape(requested) + '"]') : null;
        if (target) {
          var group = Array.prototype.filter.call(cards, function (card) {
            return card.dataset.tab === target.dataset.tab;
          });
          show(target.dataset.tab, Math.floor(group.indexOf(target) / perPage) + 1);
          if (getModal()) {
            openDetail(target);
          }
          else {
            window.addEventListener('load', function () {
              openDetail(target);
            });
          }
        }
      });
    }
  };
})(Drupal, once);
