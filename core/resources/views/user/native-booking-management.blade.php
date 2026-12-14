@extends('user.layout')
@section('content')
<div class="container py-4" id="native-booking-owner">
<h1>Bookings</h1>
@if($company === null)
<p class="alert alert-warning" role="status">Sign in through Titan Central to manage bookings for your company.</p>
@else
<div id="nb-notice" role="status" aria-live="polite" class="mb-3"></div>

<section class="mb-4" aria-labelledby="nb-day-title">
 <h2 id="nb-day-title">Bookings</h2>
 <form id="nb-filter" class="form-inline mb-2">
  <label class="mr-2">From <input class="form-control ml-1" type="date" name="from" required></label>
  <label class="mr-2">To <input class="form-control ml-1" type="date" name="to" required></label>
  <label class="mr-2"><input type="checkbox" name="cancelled"> Show cancelled</label>
  <button class="btn btn-primary" type="submit">Show</button>
 </form>
 <table class="table" id="nb-bookings"><thead><tr><th>When</th><th>Service</th><th>Staff</th><th>Customer</th><th>Status</th><th></th></tr></thead><tbody></tbody></table>
</section>

<section class="mb-4" aria-labelledby="nb-new-title">
 <h2 id="nb-new-title">New booking</h2>
 <form id="nb-find" class="form-inline mb-2">
  <label class="mr-2">Service <select class="form-control ml-1" name="service_id" required></select></label>
  <label class="mr-2">Staff <select class="form-control ml-1" name="staff_id"><option value="">Any</option></select></label>
  <label class="mr-2">Date <input class="form-control ml-1" type="date" name="date" required></label>
  <button class="btn btn-primary" type="submit">Find times</button>
 </form>
 <div id="nb-slots" class="mb-2"></div>
 <form id="nb-book" hidden>
  <p id="nb-chosen"></p>
  <div class="row">
   <div class="col-md-4"><label>Customer name<input class="form-control" name="name" maxlength="160" required></label></div>
   <div class="col-md-4"><label>Email<input class="form-control" type="email" name="email" maxlength="254" required></label></div>
   <div class="col-md-4"><label>Phone<input class="form-control" type="tel" name="phone" maxlength="40"></label></div>
  </div>
  <button class="btn btn-primary" type="submit">Book</button>
 </form>
</section>

<section class="mb-4" aria-labelledby="nb-setup-title">
 <h2 id="nb-setup-title">Set up</h2>
 <div class="row">
  <div class="col-md-6">
   <h3>Locations</h3><ul id="nb-locations"></ul>
   <form id="nb-location-form" class="mb-3">
    <label>Name<input class="form-control" name="name" maxlength="120" required></label>
    <label>Time zone<input class="form-control" name="timezone" value="Australia/Melbourne" required></label>
    <button class="btn btn-outline-primary" type="submit">Add location</button>
   </form>
   <h3>Services</h3><ul id="nb-services"></ul>
   <form id="nb-service-form" class="mb-3">
    <label>Location<select class="form-control" name="location_id" required></select></label>
    <label>Name<input class="form-control" name="name" maxlength="120" required></label>
    <label>Length (minutes)<input class="form-control" type="number" name="duration_minutes" min="5" max="1440" value="60" required></label>
    <label>Price (dollars, GST included)<input class="form-control" type="number" name="price" min="0" step="0.01" value="0"></label>
    <button class="btn btn-outline-primary" type="submit">Add service</button>
   </form>
  </div>
  <div class="col-md-6">
   <h3>Staff</h3><ul id="nb-staff"></ul>
   <form id="nb-staff-form" class="mb-3">
    <label>Name<input class="form-control" name="display_name" maxlength="120" required></label>
    <button class="btn btn-outline-primary" type="submit">Add staff member</button>
   </form>
   <form id="nb-staff-edit" hidden class="border p-2">
    <h4 id="nb-staff-edit-title"></h4>
    <fieldset><legend>Services they offer</legend><div id="nb-staff-services"></div></fieldset>
    <fieldset><legend>Weekly hours</legend>
     <label>Location<select class="form-control" name="location_id"></select></label>
     <table class="table table-sm"><thead><tr><th>Day</th><th>Opens</th><th>Closes</th></tr></thead><tbody id="nb-hours"></tbody></table>
     <p class="small">Leave a day empty when they do not work. One block per day here.</p>
    </fieldset>
    <button class="btn btn-primary" type="submit">Save staff member</button>
    <button class="btn btn-outline-danger" type="button" id="nb-staff-archive">Remove staff member</button>
   </form>
  </div>
 </div>
</section>
@endif
</div>
@if($company !== null)
<script>window.NativeBookingOwner={base:@json(url('/user/bookings')),csrf:@json(csrf_token())};</script>
<script src="{{ asset('assets/user/js/titan-native-owner.js') }}" defer></script>
@endif
@endsection
