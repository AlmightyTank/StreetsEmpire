# Development roadmap

Revised 2026-12-27 from the [repository audit](audit/README.md). It follows the owner's decisions D-01 to D-06 and replaces the milestone list in the v0.0A master specification.

Completed slices keep their names. New work continues the lettering inside each milestone. Current status is in the [progress tracker](PROGRESS.md).

## Order of work

The milestone numbers group related features; they are not a strict build order. The first goal is a small game that works from end to end:

1. **Playable core**: v0.0L, v0.0M, v0.1F to v0.1H, v0.2G to v0.2H, v0.3G, v0.8A. A player can register, spend turns, shop and see their empire.
2. **Competition**: v0.7A, v0.4G to v0.4J. Rankings and real combat.
3. **Depth**: the rest of v0.2 to v0.5.
4. **Community and seasons**: v0.6, the rest of v0.7.
5. **Readiness**: the rest of v0.8, then v0.9 to v1.0.

Staff suspension and the audit log (v0.9A) must exist before any outside player joins.

## Rules for every slice

A slice is done only when all of these are true:

- All offline suites and PHPUnit pass locally, and the dependency audit reports no high or critical issue.
- Every action that changes state is atomic, needs a valid form token, is safe to repeat, and has a test with simultaneous requests.
- Balance values come from the round's rules, not from code or database triggers.
- Each new formula is documented with worked examples that match its tests.
- Migrations only add or widen, and are tested on a populated database.
- New pages work at 360px and 1024px wide, by keyboard, and without JavaScript.
- The progress tracker and relevant documents are updated.
- No GitHub Actions, paid services or automatic deployment.

---

## v0.0 Planning and architecture

**Done:** A to M, and the audit. Evidence: [L](development/v0.0L-baseline-repair.md), [M](development/v0.0M-container-images.md). Merged into `main` on 2026-12-27, which completes the milestone.

| Slice | Work | Acceptance criteria |
|---|---|---|
| **L** Baseline repair | Dependencies, login, concurrency harness | No dependency advisories. 8 simultaneous correct logins all succeed. A repository test races purchases, sales, scouting, registration, invitations and removals on separate connections. Rollback is refused on populated tables. Image scan has been run and recorded. D-01 to D-06 are recorded |
| **M** Container images | Replace or rebuild base images that fail the scan | `scripts/validate-local.sh` passes from start to finish, scan included. Compilers and headers are absent from the runtime image. PHP, PostgreSQL and Laravel versions stay the same, or a change is approved |

**Milestone complete when** the foundation branch is merged into `main` with every local check passing.

## v0.1 Accounts and player foundation

**Done, rules only:** A identity, B rounds, C empire and turns, D rewards, E integration.

**Done, usable by visitors:** F, G, H. Evidence: [F](development/v0.1F-live-accounts.md), [G](development/v0.1G-join-round.md), [H](development/v0.1H-characters.md). H uses draft types until the owner approves them.

| Slice | Work | Acceptance criteria |
|---|---|---|
| **F** Live accounts | Register, log in, log out; live rule type; database guards no longer tied to the test database | A visitor can register and log in through the browser. Forged and tokenless forms are rejected. Repeated wrong passwords from one address do not lock the owner out. Test-only rules still cannot run live |
| **G** Join a round | Registration window, starting resources, empire creation | One empire per account per round, including under simultaneous requests. Starting resources come from the round's rules |
| **H** Characters | Name and one of six types | Every type has at least one bonus and one penalty, shown before choosing. The type is fixed for the round |
| **I** Recovery and settings | Password change and reset, session list, preferences | Reset links expire and work once. Changing a password ends other sessions. No email service is required to run locally |

**Milestone complete when** a new visitor reaches their own Headquarters page without staff help.

## v0.2 Turns and economy

**Done, rules only:** A scouting, B income, C production, D upkeep, E departures, F integration.

| Slice | Work | Acceptance criteria |
|---|---|---|
| **G** Fast ledger | Check new events only; scheduled full replay | Action time at 5,000 events is within 20% of the time at 1 event. The scheduled check detects a deliberately altered balance |
| **H** Earn Money and Recruit pages | Scouting, production and payout; bulk spending; turn history | Results match the formulas line by line. Spending all turns is one action. Turn history accounts for every turn gained, spent or lost |
| **I** Economy corrections | Fair pay, automatic departures, district differences, medicine use | F-01, F-02, F-04 and F-06 are fixed. No payout setting is best in every simulated case |
| **J** Bank | Deposit, withdraw, fee, daily limit | Bank money cannot be robbed. No sequence of deposits and withdrawals creates money. No balance goes negative |
| **K** Recovery | Help for bankrupt players | A player with no cash and no crew can recover within one day of turns. Using it deliberately never pays more than normal play |

**Milestone complete when** 28-day simulations of at least five play styles show no endless money source and no style above twice the median.

## v0.3 Store, equipment and valuation

**Done, rules only:** A catalogue, B buying, C selling, D equipment, E partial net worth, F integration.

| Slice | Work | Acceptance criteria |
|---|---|---|
| **G** Store and Equipment pages | Four shops, exact prices, owned amounts | Items that cannot be sold show no sell control and the server rejects the attempt. An outdated price is never charged silently |
| **H** Full net worth | Value for every asset | Every asset has a value. No purchase raises net worth. The stored figure equals a full recalculation |
| **I** Properties and businesses | Buy, upgrade, sell; income and upkeep | Prices rise with each one owned. Payback time is documented per property. Income stops when upkeep is unpaid. Buying then selling always loses money |

**Milestone complete when** F-05 is resolved: simulated wealthy players still have worthwhile purchases in the final week.

## v0.4 Combat and competition

**Done, rules only and without results:** A encounters, B target list, C settlement, D participation, E history, F integration.

| Slice | Work | Acceptance criteria |
|---|---|---|
| **G** Strength | One calculation for offence and defence | Displayed strength equals the strength used in a fight. Every input named in the brief changes the result in a tested direction |
| **H** Attack and robbery | Outcomes, losses, loot | Loot leaves one player and reaches the other exactly. Losses never exceed what is owned. Simulated win rates match the documented odds within 1 point |
| **I** Protection | New players, range, repeat attacks, cooldowns | New players cannot be attacked. The fifth win over one target in a day earns under a quarter of the first. Several attackers on one target trigger growing protection |
| **J** Reports and defence | Reports for both sides; defence settings | Each side sees only what it is allowed to. Reports explain the result with numbers |
| **K** Espionage and sabotage | Spy, disrupt, counter-spy | Intelligence is dated and may be partial. Failure can expose the spy. Sabotage has a documented maximum loss |
| **L** Territory and cities | Claim, hold and lose areas | Each area has one holder at all times, including under simultaneous claims. A holding limit prevents total control |
| **M** Retaliation | Limited response to an attacker | Retaliation has a time limit, is usable once per attack, and cannot be used to bypass range rules repeatedly |

**Milestone complete when** simulations of all character types show no type winning more than 55% against equal investment, and combat exploits from the test plan all fail.

## v0.5 Alliances and diplomacy

**Done, rules only:** A creation, B invitations, C removal, D visibility and enemies, E history, F integration.

| Slice | Work | Acceptance criteria |
|---|---|---|
| **G** Alliance pages | Create, find, apply, invite, leave; names and tags | The 20-member limit holds under simultaneous joins. Names and tags are unique and moderated |
| **H** Ranks and permissions | Leader, officers, transfer, disband | Every permission is tested as allowed and denied. A leader cannot leave an alliance without a successor |
| **I** Treasury | Contributions and spending | Every payment names a person. Treasury totals equal the sum of its records. It cannot be used to pass wealth to a new account without limits |
| **J** Messages and announcements | Private channel | Access ends the moment a member leaves |
| **K** Diplomacy | Allies, enemies, truces | Both sides must accept an agreement. Allies cannot attack each other |
| **L** War and peace | Declaration, scoring, peace, history | Score comes only from recorded fights. Wars end by peace, time limit or disbanding. Finished records cannot change |
| **M** Alliance support | Coordinated attack and defence | A shared unit is never used in two fights at once. Support has a documented maximum effect |

**Milestone complete when** two test alliances complete a full war, from declaration to archived record, through the browser.

## v0.6 Messaging, forums and social

| Slice | Work | Acceptance criteria |
|---|---|---|
| **A** Private messages | Inbox, sent, block, report | Only the two players can read a message. Blocking works in both directions. Script content appears as plain text |
| **B** Forums | Boards, topics, replies, moderation | Edits are marked. Pages stay under 200 ms with 100,000 posts |
| **C** Notifications and news | Alerts, unread counts, announcements | Counts match actual unread items. Reading an alert clears it everywhere |
| **D** Profiles and search | Public profile, find player, contacts | Profiles never reveal exact cash, weapons or login name |

**Milestone complete when** limits stop message and forum flooding, and staff can act on a report.

## v0.7 Rankings, seasons and records

| Slice | Work | Acceptance criteria |
|---|---|---|
| **A** Player rankings | Scheduled snapshot, nearby players, movement | Ranks are unique with a documented tie rule. Generation for 10,000 players takes under 10 seconds |
| **B** Alliance rankings | Worth, war record | Each member is counted once |
| **C** Round closing | Freeze, final standings, archive | B-04 is fixed. No action lands after closing. A crash part-way can be resumed with the same result |
| **D** Next round | New round, permanent accounts | No resource carries over. Accounts, achievements and records do |
| **E** Hall of fame and achievements | Awards, statistics, past seasons | Awards can be recalculated from records. They give no advantage in play |
| **F** Returning players | Catch-up support | Late joiners have a documented path to the middle ranks, tested by simulation |

**Milestone complete when** a shortened round runs from registration to archive and into the next, unattended.

## v0.8 Classic browser interface

| Slice | Work | Acceptance criteria |
|---|---|---|
| **A** Page frame | Status bar, navigation, styles, icons | Matches the approved mockup. All status values come from the server. No link leads to an unfinished page |
| **B** Headquarters and Organization | Summary, events, crew management | All essential information in the brief is visible without scrolling at 1024x768 |
| **C** Help and Statistics | Rules, formulas, beginner guide | Every live formula is explained. Numbers are read from the round's rules |
| **D** Accessibility and consistency pass | All pages | Every text colour reaches 4.5 contrast. All pages work by keyboard, at 200% zoom and on phones. No page exceeds 50 KB before player content |

**Milestone complete when** all 19 navigation entries lead to finished pages.

## v0.9 Administration, balancing and security

| Slice | Work | Acceptance criteria |
|---|---|---|
| **A** Staff access and audit log | Roles, second login factor, suspension | Every staff action records who, what, when and why. The log cannot be edited. A suspended player is signed out at once |
| **B** Player and content moderation | Search, reports, sanctions, appeals | Moderators cannot change balances. Private messages open only through a report |
| **C** Economy monitoring | Money created and removed, transaction and combat search | Daily totals reconcile to the ledger. Any mismatch raises an alert |
| **D** Suspicious activity | Linked accounts, one-sided transfers, automation | Reports show evidence and never punish automatically. Shared addresses alone raise no case |
| **E** Balance and round control | Edit rules for future rounds, announcements | An active round's rules cannot change. Changes need a preview and a reason |
| **F** Health and backups | Status page, backup, restore | A restore to a clean machine is rehearsed, timed and passes the ledger check |
| **G** Security review | Whole application | No open high or critical finding. Every route has a tested permission rule |

**Milestone complete when** a full round can be run without direct database access.

## v0.10 Integration and performance testing

| Slice | Work | Acceptance criteria |
|---|---|---|
| **A** Full-round simulation | Hundreds of scripted players through the real pages | A 28-day round completes with a clean ledger check |
| **B** Load | 10,000 accounts, 500 active at once | 95% of pages under 300 ms and actions under 500 ms on the target server, with no errors |
| **C** Failure tests | Restarts, full disk, lost database connection | No lost or repeated action. Service recovers without manual data repair |

**Milestone complete when** results, hardware and commands are published in the repository.

## v0.11 Closed beta

| Slice | Work | Acceptance criteria |
|---|---|---|
| **A** Invited round | Invitation codes, feedback form | One full round with at least 25 invited players |
| **B** Tuning | Fix and rebalance | No open bug that loses or creates resources. Changes apply to the next round only |

**Milestone complete when** a second beta round finishes with no emergency change.

## v0.12 Release preparation

| Slice | Work | Acceptance criteria |
|---|---|---|
| **A** Production setup | Non-root containers, HTTPS, separate database roles, runbook | A new server is set up from the document alone. Hosting cost is recorded and approved |
| **B** Policies | Rules, privacy, retention, account deletion | Published in the game. Deleting an account removes personal data and keeps the ledger consistent |

**Milestone complete when** a rehearsal release and rollback both succeed.

## v1.0 Public launch

- The owner has approved the launch in writing.
- Every milestone above is complete, with no open high or critical issue.
- Backups run daily and the latest restore rehearsal is under 30 days old.
- The first public round's rules, dates and starting resources are published at least 7 days ahead.
- Nothing that affects play can be bought.
