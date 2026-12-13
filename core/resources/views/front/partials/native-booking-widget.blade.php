{{-- Booking on the native core (#46, #47). Shown only when NativePublicSite::enabledForSite() is true for this host. --}}
<section class="titan-booking-widget" data-native-booking-widget data-endpoint="/titan-booking/v2" aria-labelledby="native-booking-title">
 <div class="titan-booking-heading"><h2 id="native-booking-title">{{ $verticalBookingLabels['title'] ?? 'Book a time' }}</h2></div>
 <form data-native-search>
  @csrf
  <label>{{ $verticalBookingLabels['service'] ?? 'Service' }}<select name="service_id" required disabled><option value="">Loading services…</option></select></label>
  <label>{{ $verticalBookingLabels['staff'] ?? 'Professional' }}<select name="staff_id" disabled><option value="">Any available</option></select></label>
  <label>Date<input name="date" type="date" required></label>
  <div class="titan-booking-actions"><button type="submit">Show available times</button></div>
 </form>
 <p role="status" aria-live="polite" data-native-status>Loading services…</p>
 <ul data-native-slots aria-label="Available start times"></ul>
 <form data-native-details hidden autocomplete="on">
  <p data-native-selected></p>
  <label>Name<input name="name" autocomplete="name" maxlength="120" required></label>
  <label>Email<input name="email" type="email" autocomplete="email" maxlength="200" required></label>
  <label>Phone<input name="phone" type="tel" autocomplete="tel" maxlength="32"></label>
  <label><input type="checkbox" name="consent" required> I agree to be contacted about this booking.</label>
  <div class="titan-booking-actions"><button type="submit">Confirm booking</button><button type="button" class="titan-booking-reset" data-native-reset>Choose another time</button></div>
 </form>
 <p role="status" aria-live="polite" data-native-result></p>
</section>
<link rel="stylesheet" href="{{ asset('assets/front/css/titan-booking-widget.css') }}">
<script src="{{ asset('assets/front/js/titan-native-booking.js') }}" defer></script>
