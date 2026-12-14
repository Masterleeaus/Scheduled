# Who owns booking data (Scheduled #46)

Scheduled (app.scheduledat.work, product ID `scheduled`) is the one place where bookings are decided.
Other apps read or request through versioned contracts; none of them keeps its own copy of
availability or decides a booking on its own.

| Data | Owner | How others use it |
| --- | --- | --- |
| Companies, people, sign-in, memberships | Titan Central (titanzero.pro, Logto) | Scheduled reads the company only from the Central session (`central_session.organisation_id`) or, for a public website, from the verified hostname linked to that company. |
| Locations, services, staff, weekly hours, time off | Scheduled | Owner screen and `/user/bookings` JSON routes. Contract: `docs/NATIVE_BOOKING_CONTRACT.md`. |
| Availability, holds, bookings, cancellations | Scheduled | One engine (`App\Booking\Native\NativeBookingEngine`) in the shared PostgreSQL database, with row level security on `company_id`. Websites use `/titan-booking/v2`; owners use `/user/bookings`. |
| Booking reminders and calendar views | Scheduled | Planned, not built on the native core yet (#47, #65). |
| Field jobs and dispatch | Sorted (app.sortedat.work) | Planned: reads Scheduled bookings through the versioned contract; does not create its own availability. |
| AI requests (suggestions, scheduling recommendations) | Supercharged (app.superchargedat.work) | Planned (#60, #63): Supercharged suggests; Scheduled checks and commits through the same engine. |
| Training content | Skilled (app.skilledat.work) | No booking data. |
| Payments (PayPal) | Scheduled checkout, billing through Central | Planned on the native core (#64). |

Rules that follow from this:

- A booking is confirmed only by `NativeBookingEngine::commit` (directly or through a hold). Nothing else writes `booking_bookings`.
- Every read and write runs in one transaction that sets `titan.company_id`; a company never sees another company's rows.
- Contract changes raise `CONTRACT_VERSION` and keep the old shape until every consumer moves.
- The Cleanto sidecar stays only for owners who still sign in locally. Central sessions and linked websites use the native core; the sidecar is removed once its remaining features (payments, reminders, recurring services) have native equivalents.

"Planned" rows describe intended ownership, not working features.
