/* Owner booking screen on the native core (/user/bookings). Scheduled #46, #47.
 * Plain browser script; the pure helpers are exported for node tests. */
(function (root) {
  'use strict';

  var DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

  var helpers = {
    DAYS: DAYS,
    /** "2026-12-29T09:00:00+11:00" -> "Tue 29 Dec, 9:00 am" in the location's own time. */
    when: function (iso) {
      var m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(String(iso || ''));
      if (!m) { return ''; }
      var d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3]));
      var names = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
      var months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
      var h = +m[4];
      return names[d.getUTCDay()] + ' ' + (+m[3]) + ' ' + months[+m[2] - 1] + ', ' + (h % 12 === 0 ? 12 : h % 12) + ':' + m[5] + ' ' + (h < 12 ? 'am' : 'pm');
    },
    /** Dollars typed by the owner -> whole cents, or null when it is not a price. */
    cents: function (text) {
      var s = String(text == null ? '' : text).trim();
      if (s === '') { return 0; }
      if (!/^\d{1,7}(\.\d{1,2})?$/.test(s)) { return null; }
      var parts = s.split('.');
      return parseInt(parts[0], 10) * 100 + (parts[1] ? parseInt((parts[1] + '0').slice(0, 2), 10) : 0);
    },
    /** Rows of the weekly hours table -> the API's hours list; empty days are skipped. */
    hours: function (rows) {
      var out = [];
      (rows || []).forEach(function (r, i) {
        if (r.opens && r.closes) { out.push({ iso_weekday: i + 1, opens: r.opens, closes: r.closes }); }
      });
      return out;
    },
    /** The API's hours for one location -> seven rows for the table. */
    rows: function (weekly, locationId) {
      var rows = DAYS.map(function () { return { opens: '', closes: '' }; });
      (weekly || []).forEach(function (h) {
        if (h.location_id === Number(locationId) && rows[h.iso_weekday - 1].opens === '') {
          rows[h.iso_weekday - 1] = { opens: h.opens, closes: h.closes };
        }
      });
      return rows;
    },
    key: function (prefix) {
      var c = root.crypto || (typeof require === 'function' ? require('crypto').webcrypto : null);
      var bytes = new Uint8Array(16);
      c.getRandomValues(bytes);
      return prefix + '-' + Array.prototype.map.call(bytes, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    },
    message: function (status, body) {
      var code = body && body.error;
      if (code === 'central_session_required') { return 'Sign in through Titan Central to manage bookings.'; }
      if (code === 'slot_unavailable') { return 'That time is no longer free.'; }
      if (code === 'version_conflict') { return 'This booking changed since you loaded it. Refresh and try again.'; }
      if (code === 'already_cancelled') { return 'That booking is already cancelled.'; }
      if (status === 429) { return 'Too many changes in a minute. Wait a moment and try again.'; }
      if (body && body.message) { return body.message; }
      return 'Something went wrong. Please try again.';
    }
  };

  if (typeof module === 'object' && module.exports) {
    module.exports = helpers;
    return;
  }

  var cfg = root.NativeBookingOwner;
  var page = document.getElementById('native-booking-owner');
  if (!cfg || !page) { return; }
  var $ = function (id) { return document.getElementById(id); };
  var notice = $('nb-notice');
  var cat = null;
  var editing = null;
  var chosen = null;

  function call(method, path, body) {
    var opts = { method: method, credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': cfg.csrf } };
    if (body) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
    return fetch(cfg.base + path, opts).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (data) {
        if (!res.ok) { throw { status: res.status, body: data }; }
        return data;
      });
    });
  }
  function say(text) { notice.textContent = text; }
  function fail(err) { say(helpers.message(err && err.status, err && err.body)); }
  function el(tag, text) { var e = document.createElement(tag); if (text != null) { e.textContent = text; } return e; }
  function opt(value, text) { var o = el('option', text); o.value = value; return o; }
  function name(list, id) { var f = (list || []).filter(function (x) { return x.id === id; })[0]; return f ? (f.name || f.display_name) : '#' + id; }

  function load() {
    return call('GET', '/catalogue').then(function (c) { cat = c; draw(); }, fail);
  }
  function draw() {
    var locs = $('nb-locations'); locs.textContent = '';
    cat.locations.forEach(function (l) { locs.appendChild(el('li', l.name + ' (' + l.timezone + ')')); });
    var svcs = $('nb-services'); svcs.textContent = '';
    cat.services.forEach(function (s) {
      var li = el('li', s.name + ', ' + s.duration_minutes + ' min, ' + (s.price_cents / 100).toFixed(2) + ' ' + s.currency + ' ');
      var b = el('button', 'Remove'); b.type = 'button'; b.className = 'btn btn-link btn-sm';
      b.addEventListener('click', function () {
        if (!root.confirm('Remove ' + s.name + '? Existing bookings stay.')) { return; }
        call('POST', '/services/' + s.id + '/archive', {}).then(function () { say('Service removed.'); load(); }, fail);
      });
      li.appendChild(b); svcs.appendChild(li);
    });
    var staff = $('nb-staff'); staff.textContent = '';
    cat.staff.forEach(function (p) {
      var li = el('li');
      var b = el('button', p.display_name); b.type = 'button'; b.className = 'btn btn-link p-0';
      b.addEventListener('click', function () { edit(p); });
      li.appendChild(b); staff.appendChild(li);
    });
    [$('nb-service-form').location_id, $('nb-staff-edit').location_id].forEach(function (sel) {
      var keep = sel.value; sel.textContent = '';
      cat.locations.forEach(function (l) { sel.appendChild(opt(String(l.id), l.name)); });
      if (keep) { sel.value = keep; }
    });
    var svcSel = $('nb-find').service_id; var keepSvc = svcSel.value; svcSel.textContent = '';
    cat.services.forEach(function (s) { svcSel.appendChild(opt(String(s.id), s.name)); });
    if (keepSvc) { svcSel.value = keepSvc; }
    fillFindStaff();
  }
  function fillFindStaff() {
    var sel = $('nb-find').staff_id; sel.textContent = ''; sel.appendChild(opt('', 'Any'));
    var sid = Number($('nb-find').service_id.value);
    cat.staff.filter(function (p) { return p.service_ids.indexOf(sid) !== -1; }).forEach(function (p) { sel.appendChild(opt(String(p.id), p.display_name)); });
  }

  function edit(p) {
    editing = p;
    var f = $('nb-staff-edit'); f.hidden = false;
    $('nb-staff-edit-title').textContent = p.display_name;
    var box = $('nb-staff-services'); box.textContent = '';
    cat.services.forEach(function (s) {
      var l = el('label'); l.className = 'd-block';
      var c = el('input'); c.type = 'checkbox'; c.value = String(s.id); c.checked = p.service_ids.indexOf(s.id) !== -1;
      l.appendChild(c); l.appendChild(document.createTextNode(' ' + s.name)); box.appendChild(l);
    });
    drawHours();
  }
  function drawHours() {
    var rows = helpers.rows(editing.weekly_hours, $('nb-staff-edit').location_id.value);
    var body = $('nb-hours'); body.textContent = '';
    DAYS.forEach(function (d, i) {
      var tr = el('tr'); tr.appendChild(el('td', d));
      ['opens', 'closes'].forEach(function (k) {
        var td = el('td'); var inp = el('input'); inp.type = 'time'; inp.className = 'form-control form-control-sm';
        inp.value = rows[i][k]; inp.setAttribute('data-day', String(i)); inp.setAttribute('data-k', k);
        inp.setAttribute('aria-label', d + ' ' + k); td.appendChild(inp); tr.appendChild(td);
      });
      body.appendChild(tr);
    });
  }
  $('nb-staff-edit').location_id.addEventListener('change', function () { if (editing) { drawHours(); } });
  $('nb-staff-edit').addEventListener('submit', function (e) {
    e.preventDefault();
    var ids = Array.prototype.map.call($('nb-staff-services').querySelectorAll('input:checked'), function (c) { return Number(c.value); });
    var rows = DAYS.map(function () { return { opens: '', closes: '' }; });
    Array.prototype.forEach.call($('nb-hours').querySelectorAll('input'), function (inp) { rows[+inp.getAttribute('data-day')][inp.getAttribute('data-k')] = inp.value; });
    var loc = Number($('nb-staff-edit').location_id.value);
    call('POST', '/staff/' + editing.id + '/services', { service_ids: ids })
      .then(function () { return loc ? call('POST', '/staff/' + editing.id + '/hours', { location_id: loc, hours: helpers.hours(rows) }) : null; })
      .then(function () { say(editing.display_name + ' saved.'); $('nb-staff-edit').hidden = true; editing = null; load(); }, fail);
  });
  $('nb-staff-archive').addEventListener('click', function () {
    if (!editing || !root.confirm('Remove ' + editing.display_name + '? Existing bookings stay.')) { return; }
    call('POST', '/staff/' + editing.id + '/archive', {}).then(function () { say('Staff member removed.'); $('nb-staff-edit').hidden = true; editing = null; load(); }, fail);
  });

  $('nb-location-form').addEventListener('submit', function (e) {
    e.preventDefault(); var f = e.target;
    call('POST', '/locations', { name: f.name.value, timezone: f.timezone.value }).then(function () { f.name.value = ''; say('Location added.'); load(); }, fail);
  });
  $('nb-service-form').addEventListener('submit', function (e) {
    e.preventDefault(); var f = e.target; var c = helpers.cents(f.price.value);
    if (c === null) { say('Enter the price in dollars, for example 99 or 99.50.'); return; }
    call('POST', '/services', { location_id: Number(f.location_id.value), name: f.name.value, duration_minutes: Number(f.duration_minutes.value), price_cents: c })
      .then(function () { f.name.value = ''; say('Service added.'); load(); }, fail);
  });
  $('nb-staff-form').addEventListener('submit', function (e) {
    e.preventDefault(); var f = e.target;
    call('POST', '/staff', { display_name: f.display_name.value }).then(function () { f.display_name.value = ''; say('Staff member added. Choose them to set services and hours.'); load(); }, fail);
  });

  $('nb-find').service_id.addEventListener('change', fillFindStaff);
  $('nb-find').addEventListener('submit', function (e) {
    e.preventDefault(); var f = e.target; var box = $('nb-slots'); box.textContent = ''; $('nb-book').hidden = true; chosen = null;
    var q = '?service_id=' + encodeURIComponent(f.service_id.value) + '&date=' + encodeURIComponent(f.date.value) + (f.staff_id.value ? '&staff_id=' + encodeURIComponent(f.staff_id.value) : '');
    call('GET', '/availability' + q).then(function (d) {
      if (!(d.slots || []).length) { box.textContent = 'No free times that day.'; return; }
      d.slots.forEach(function (s) {
        var b = el('button', helpers.when(s.starts_at) + ' with ' + name(cat.staff, s.staff_id)); b.type = 'button'; b.className = 'btn btn-outline-secondary btn-sm mr-1 mb-1';
        b.addEventListener('click', function () { chosen = { slot: s, service_id: Number(f.service_id.value), key: helpers.key('owner') }; $('nb-chosen').textContent = b.textContent; $('nb-book').hidden = false; });
        box.appendChild(b);
      });
    }, fail);
  });
  $('nb-book').addEventListener('submit', function (e) {
    e.preventDefault(); if (!chosen) { return; } var f = e.target;
    call('POST', '', { service_id: chosen.service_id, staff_id: chosen.slot.staff_id, starts_at: chosen.slot.starts_at, idempotency_key: chosen.key,
      customer: { name: f.name.value, email: f.email.value, phone: f.phone.value || null } })
      .then(function () { say('Booked.'); f.reset(); f.hidden = true; $('nb-slots').textContent = ''; chosen = null; list(); }, fail);
  });

  function list() {
    var f = $('nb-filter');
    if (!f.from.value || !f.to.value) { return; }
    var q = '?from=' + f.from.value + '&to=' + f.to.value + (f.cancelled.checked ? '' : '&status=confirmed');
    call('GET', q).then(function (d) {
      var body = $('nb-bookings').querySelector('tbody'); body.textContent = '';
      (d.bookings || []).forEach(function (b) {
        var tr = el('tr');
        [helpers.when(b.starts_at), name(cat && cat.services, b.service_id), name(cat && cat.staff, b.staff_id), b.customer.name + ' <' + b.customer.email + '>', b.status]
          .forEach(function (t) { tr.appendChild(el('td', t)); });
        var td = el('td');
        if (b.status === 'confirmed') {
          var c = el('button', 'Cancel'); c.type = 'button'; c.className = 'btn btn-outline-danger btn-sm';
          c.addEventListener('click', function () {
            if (!root.confirm('Cancel the booking for ' + b.customer.name + ' on ' + helpers.when(b.starts_at) + '?')) { return; }
            call('POST', '/' + b.id + '/cancel', { version: b.version }).then(function () { say('Booking cancelled.'); list(); }, fail);
          });
          td.appendChild(c);
        }
        tr.appendChild(td); body.appendChild(tr);
      });
      if (!(d.bookings || []).length) { var tr = el('tr'); var td = el('td', 'No bookings in these dates.'); td.colSpan = 6; tr.appendChild(td); body.appendChild(tr); }
    }, fail);
  }
  $('nb-filter').addEventListener('submit', function (e) { e.preventDefault(); list(); });

  var today = new Date(); var iso = function (d) { return d.toISOString().slice(0, 10); };
  $('nb-filter').from.value = iso(today);
  $('nb-filter').to.value = iso(new Date(today.getTime() + 13 * 86400000));
  load().then(list);
})(typeof window !== 'undefined' ? window : globalThis);
