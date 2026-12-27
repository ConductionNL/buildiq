# The Add widget register picker lists the app's own register first

## Why
A maker adding a Statistic widget had to hunt through every register on the instance to find the app's own data (buildiq#2645).

## What changes
The page designer provides the app's own per-version register to the register pickers under it. nextcloud-vue's `CnRegisterSchemaSelect` lists a provided register first and preselects it while none is chosen. Outside the builder nothing is provided, so the list is as before.

## Out of scope
Checking on a live stack that OpenRegister's register list returns the per-version register at all (first task of the story).
