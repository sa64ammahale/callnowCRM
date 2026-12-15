# Back office connector accounts

Admin and Super Admin keep full access to every connector. The new access is that Back Office can manage the same Connectors section: the accounts directory, add, edit, and the connector report for every connector.

A Manager, Supervisor, or Officer still sees only the report for a connector where they hold their own seat. They do not get the accounts page. The payout percent stays visible only to Admin and Super Admin.

The directory and the edit form do not include the mobile number in the first response. View loads that one number. Viewing it is stored as `PHONE_VIEW` and the activity details include the mobile number. Adding a connector is `INSERT` and editing one is `UPDATE`. Both include the mobile number, and an edit includes the previous number when it changed.
