## ADDED Requirements

### Requirement: The admin page is drawn in tabs [MVP]
The admin settings page MUST be one `CnAdminSettingsShell` in the board look with the tab strip General and
Starter templates, drawn as underline tabs, with only the open tab's panel mounted. The open tab MUST be the URL
fragment (`#<id>`), so a link opens it, a reload keeps it and a change of the fragment opens the tab it names.

#### Scenario: The page opens on General
- GIVEN a Nextcloud admin opens Administration → Buildiq without naming a tab
- THEN the General tab MUST be open
- AND the version card MUST be its first card, followed by the Configuration section
- AND the Install starter templates action MUST NOT be mounted

#### Scenario: A link opens the Starter templates tab
- GIVEN a Nextcloud admin opens the admin page with `#templates` in the address
- THEN the Starter templates tab MUST be open and show the Install starter templates action
- AND the Configuration section MUST NOT be mounted

#### Scenario: An anchor that names no tab opens General
- GIVEN a link to the admin page with `#section-store` (the Template store row of the Integrations page)
- THEN the General tab MUST be open and the Template registry heading MUST be on the page
