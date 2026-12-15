# Official bank names on leads

## Save rule

The bank stored on a lead must be one of the active official bank names from `getActiveBankNames()`, or empty when the stage does not already require a bank. Add, edit, the login sheet inline edit, and the other-bank copy use a dropdown of that list. A typed short name cannot be saved.

The same check runs on the website save and on the mobile lead save. A short name from the app is refused with the message that the bank must be chosen from the official list.

`bank_name` and `login_bank_name` are both set to the chosen official name when a bank is saved, which is the current single-bank behavior.

## Existing short names

Opening a lead that already has a short name shows that name as not on the list. Saving the lead without choosing a new bank keeps the short name. Choosing an official bank replaces it.

## Cleanup

Admin and Super Admin get a cleanup list of distinct bank values on leads that are not in the active official list. Each row shows the short name and how many leads use it. Mapping it to an official bank updates `bank_name` and `login_bank_name` on every matching lead in one step and writes one activity log with the short name, the official name, and the number of leads changed.

The cleanup does not delete leads and does not change a bank that already matches the official list.
