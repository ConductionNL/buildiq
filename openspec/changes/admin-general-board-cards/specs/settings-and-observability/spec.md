## ADDED Requirements

### Requirement: The General tab draws the board's cards (REQ-BQCV-027)
The General tab of the admin page MUST show the cards that the board BqBeheerInstellingen draws, in this order:
Register, Template registry, Features, Health and Language model. Register, Template registry and Features MUST
each save on their own and send only their own keys. Features MUST hold the three admin switches: Let apps work
offline, Allow script steps in automations and Allow code on pages. Health and Language model MUST only read.

#### Scenario: A card saves only its own settings
- GIVEN an administrator on the General tab
- WHEN they switch on Let apps work offline and press Save on the Features card
- THEN the update MUST carry the three switches and no register or registry key
- AND only the Features card MUST say the settings were saved

#### Scenario: Health shows what buildiq needs
- GIVEN an administrator on the General tab, OpenRegister enabled and the background jobs run two minutes ago
- THEN the Health card MUST show OpenRegister as OK and Background jobs as OK, with when they last ran
- AND when the background jobs last ran more than an hour ago, that row MUST show Late

#### Scenario: Language model says whether a text model answers
- GIVEN an administrator on the General tab of an instance whose Task Processing has no text provider
- THEN the Language model card MUST say that no text model is set up and the AI features stay off

#### Scenario: Only an administrator learns when the background jobs ran
- GIVEN a signed-in user who is not an administrator
- WHEN they read the builder settings
- THEN `last_cron` MUST be 0

## MODIFIED Requirements

### Requirement: The admin page is drawn in tabs
The admin settings page MUST be one `CnAdminSettingsShell` in the board look with the tab strip General and
Starter templates, drawn as underline tabs, with only the open tab's panel mounted. The open tab MUST be the URL
fragment (`#<id>`), so a link opens it, a reload keeps it and a change of the fragment opens the tab it names.

#### Scenario: The page opens on General
- GIVEN a Nextcloud admin opens Administration → Buildiq without naming a tab
- THEN the General tab MUST be open
- AND the version card MUST be its first card, followed by the Register, Template registry, Features, Health and
  Language model cards
- AND the Install starter templates action MUST NOT be mounted

#### Scenario: A link opens the Starter templates tab
- GIVEN a Nextcloud admin opens the admin page with `#templates` in the address
- THEN the Starter templates tab MUST be open and show the Install starter templates action
- AND the General tab's cards MUST NOT be mounted

#### Scenario: An anchor that names no tab opens General
- GIVEN a link to the admin page with `#section-store` (the Template store row of the Integrations page)
- THEN the General tab MUST be open and the Template registry heading MUST be on the page
