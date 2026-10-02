# NeighborCare – Admin + User Backend Update

This build includes the requested user/admin integration updates.

## Included

- Admin authentication/session separation.
- User tab-isolated authentication using `sessionStorage` tokens.
- Red, working logout controls in user and admin sidebars.
- User Reports page: `pages/user-reports.html`.
- Users can report an accepted/completed volunteer from the Reports page or from History.
- User reports are inserted into the existing `reports` table and create admin notifications.
- Admin Reports page receives and manages those reports.
- Admin can review/dismiss reports and suspend/restore reported resident accounts.
- Request owners can mark an accepted/completed volunteer request as **completed** from History.
- Completing a request updates `help_requests.status`, updates the relevant offer, awards 10 kindness points once, notifies the volunteer, and notifies admins.
- Admin Request Management automatically reflects the new completed request status because it reads the same `help_requests` row.
- Registration creates residents as `active`, so they can sign in immediately; admins can later deactivate/ban them.

## Database

No new database table is required for these changes.

The existing tables used are:

- `users`
- `help_requests`
- `offers`
- `reports`
- `notifications`
- `platform_settings`

If your database already contains the current NeighborCare schema, keep using it. Do not re-import the SQL merely for these changes.
