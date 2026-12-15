# Back office connector accounts

## Access

Admin, Super Admin, and Back Office use the same Connector accounts page. A company Admin and a Back Office user see and edit only connectors under their own Admin. Super Admin sees every connector.

A Back Office user's roof is the `admin_id` on their user record. A company Admin's roof is their own user id. A Back Office user with no `admin_id` cannot add a connector and sees an empty directory.

The Connectors menu shows Accounts to Admin, Super Admin, and Back Office. Reports stay as they are: every connector for Admin and Super Admin, and only seated connectors for a Manager, Supervisor, Officer, or Back Office user who holds that seat. Accounts is not given to those other roles.

Seat dropdowns list only active people whose `admin_id` is the connector's roof. Super Admin, when editing, uses that connector's roof for the seat lists.

## Admin roof

Creating a connector stores `users.admin_id`.

- A company Admin's new connector uses that Admin's user id.
- A Back Office user's new connector uses that user's `admin_id`.
- Super Admin must choose the Admin roof. The choice is required.

An existing connector with an empty `admin_id` is assigned the `admin_id` of its Back Office seat, when that seat has one. A connector that already has an `admin_id` is left unchanged. Connectors that still have no roof stay visible only to Super Admin.

## Mobile

The directory and the edit form do not put the mobile number in the first response. The row shows a masked value and a View button. View loads that one number and reveals it. The edit field stays empty until View, then the number can be changed and saved.

## Activity log

Each event uses the existing activity log.

- Viewing a mobile is `PHONE_VIEW`. The details include the connector name, the connector user id, and the mobile number that was shown.
- Adding a connector is `INSERT`. The details include the name, login, admin roof, seats, and mobile number.
- Editing a connector is `UPDATE`. The details include the changed fields. A mobile change includes the previous number and the new number.

The log does not calculate a payout amount.
