/* Booking widget for the native core (/titan-booking/v2). Scheduled #46, #47.
 * Plain browser script; the pure helpers are exported for node tests. */
(function (root) {
  'use strict';

  var helpers = {
    /** "2026-12-29T09:00:00+11:00" -> "9:00 am" in the location's own time (the string already carries it). */
    timeLabel: function (iso) {
      var m = /T(\d{2}):(\d{2})/.exec(String(iso || ''));
      if (!m) { return ''; }
      var h = parseInt(m[1], 10);
      var suffix = h < 12 ? 'am' : 'pm';
      var h12 = h % 12 === 0 ? 12 : h % 12;
      return h12 + ':' + m[2] + ' ' + suffix;
    },
    /** Staff who offer the service, for the staff picker. */
    staffFor: function (catalogue, serviceId) {
      var id = Number(serviceId);
      return ((catalogue && catalogue.staff) || []).filter(function (s) {
        return Array.isArray(s.service_ids) && s.service_ids.indexOf(id) !== -1;
      });
    },
    price: function (service) {
      if (!service || typeof service.price_cents !== 'number' || service.price_cents <= 0) { return ''; }
      return (service.currency || 'AUD') + ' ' + (service.price_cents / 100).toFixed(2);
    },
    /** A random idempotency key; one per hold and one per booking attempt. */
    key: function (prefix) {
      var c = root.crypto || (typeof require === 'function' ? require('crypto').webcrypto : null);
      var bytes = new Uint8Array(16);
      c.getRandomValues(bytes);
      return prefix + '-' + Array.prototype.map.call(bytes, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    },
    /** Plain-language message for an error answer from the API. */
    message: function (status, body) {
      var code = body && body.error;
      if (code === 'slot_unavailable') { return 'That time has just been taken. Please choose another.'; }
      if (code === 'hold_invalid') { return 'Your held time has expired. Please choose a time again.'; }
      if (code === 'booking_not_available') { return 'Online booking is not available on this website.'; }
      if (status === 429) { return 'Too many attempts. Please wait a minute and try again.'; }
      if (code === 'invalid_request' && body.message) { return body.message; }
      return 'Something went wrong. Please try again.';
    }
  };

  if (typeof module === 'object' && module.exports) {
    module.exports = helpers;
    return;
  }

  function start(el) {
    var base = el.getAttribute('data-endpoint');
    var search = el.querySelector('[data-native-search]');
    var details = el.querySelector('[data-native-details]');
    var status = el.querySelector('[data-native-status]');
    var result = el.querySelector('[data-native-result]');
    var slotsList = el.querySelector('[data-native-slots]');
    var serviceSel = search.querySelector('[name=service_id]');
    var staffSel = search.querySelector('[name=staff_id]');
    var token = (search.querySelector('input[name=_token]') || {}).value || '';
    var catalogue = null;
    var held = null;

    function call(method, path, body) {
      var opts = { method: method, credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
      if (body) {
        opts.headers['Content-Type'] = 'application/json';
        opts.headers['X-CSRF-TOKEN'] = token;
        opts.body = JSON.stringify(body);
      }
      return fetch(base + path, opts).then(function (res) {
        return res.json().catch(function () { return {}; }).then(function (data) {
          if (!res.ok) { throw { status: res.status, body: data }; }
          return data;
        });
      });
    }
    function fail(target) {
      return function (err) { target.textContent = helpers.message(err && err.status, err && err.body); };
    }
    function option(value, text) {
      var o = document.createElement('option');
      o.value = value; o.textContent = text;
      return o;
    }
    function fillStaff() {
      staffSel.textContent = '';
      staffSel.appendChild(option('', 'Any available'));
      helpers.staffFor(catalogue, serviceSel.value).forEach(function (s) { staffSel.appendChild(option(String(s.id), s.display_name)); });
      staffSel.disabled = !serviceSel.value;
    }
    function reset() {
      held = null;
      details.hidden = true;
      slotsList.textContent = '';
    }

    call('GET', '/catalogue').then(function (data) {
      catalogue = data;
      serviceSel.textContent = '';
      serviceSel.appendChild(option('', 'Choose a service'));
      (data.services || []).forEach(function (s) {
        var p = helpers.price(s);
        serviceSel.appendChild(option(String(s.id), s.name + ' (' + s.duration_minutes + ' min' + (p ? ', ' + p : '') + ')'));
      });
      serviceSel.disabled = false;
      status.textContent = (data.services || []).length ? 'Choose a service and a date.' : 'No services are open for booking yet.';
    }, fail(status));

    serviceSel.addEventListener('change', function () { fillStaff(); reset(); });

    search.addEventListener('submit', function (e) {
      e.preventDefault();
      reset();
      var q = '?service_id=' + encodeURIComponent(serviceSel.value) + '&date=' + encodeURIComponent(search.querySelector('[name=date]').value);
      if (staffSel.value) { q += '&staff_id=' + encodeURIComponent(staffSel.value); }
      status.textContent = 'Looking for times…';
      call('GET', '/availability' + q).then(function (data) {
        var slots = data.slots || [];
        status.textContent = slots.length ? 'Choose a start time.' : 'No times are free on that day. Try another date.';
        slots.forEach(function (slot) {
          var li = document.createElement('li');
          var b = document.createElement('button');
          b.type = 'button';
          b.textContent = helpers.timeLabel(slot.starts_at);
          b.addEventListener('click', function () { hold(slot); });
          li.appendChild(b);
          slotsList.appendChild(li);
        });
      }, fail(status));
    });

    function hold(slot) {
      status.textContent = 'Holding that time…';
      call('POST', '/holds', { service_id: Number(serviceSel.value), staff_id: slot.staff_id, starts_at: slot.starts_at, idempotency_key: helpers.key('hold') })
        .then(function (h) {
          held = { hold: h, slot: slot, key: helpers.key('book') };
          details.querySelector('[data-native-selected]').textContent = 'Held for 10 minutes: ' + helpers.timeLabel(slot.starts_at) + ' on ' + String(slot.starts_at).slice(0, 10) + '.';
          details.hidden = false;
          status.textContent = 'Enter your details to confirm.';
        }, fail(status));
    }

    details.addEventListener('submit', function (e) {
      e.preventDefault();
      if (!held) { return; }
      var f = details.elements;
      result.textContent = 'Confirming…';
      call('POST', '/bookings', {
        hold_id: held.hold.id, service_id: Number(serviceSel.value), staff_id: held.slot.staff_id, starts_at: held.slot.starts_at,
        idempotency_key: held.key, customer: { name: f.name.value, email: f.email.value, phone: f.phone.value || null }
      }).then(function (b) {
        reset();
        result.textContent = 'Booked. Your reference is ' + String(b.id).slice(0, 8).toUpperCase() + '.';
      }, fail(result));
    });

    el.querySelector('[data-native-reset]').addEventListener('click', function () { reset(); status.textContent = 'Choose a start time.'; });
  }

  function boot() {
    Array.prototype.forEach.call(document.querySelectorAll('[data-native-booking-widget]'), start);
  }
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
})(typeof window !== 'undefined' ? window : globalThis);
