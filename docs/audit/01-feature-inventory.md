# Feature inventory

Audited at `ed8accc`. "Rules built" means the logic and database storage work and are tested, but only inside the test database. **Nothing here is available to a player.**

## Complete within its current scope

| Feature | Notes | Code |
|---|---|---|
| Password and session security | Argon2id, 15-character minimum, session revocation, idle and absolute expiry | `app/Application/Identity/` |
| Turn regeneration | 2 per 10 minutes, 200 maximum, offline accrual, server clock | `app/Domain/Empire/OrdinaryTurns.php` |
| Turn bonuses | 6 after 6 hours away, 5 for a poll vote | `RewardPolicy.php` |
| Scouting and recruiting | Five named districts, 1 to 200 turns per action. All districts behave the same | `ScoutPolicy.php` |
| Income and payout | Player sets payout from 1% to 99% | `IncomePolicy.php` |
| Goods production | Depends on enforcers and morale | `ProductionPolicy.php` |
| Upkeep, morale, departures | Three consumables, two morale scores | `ConsumptionPolicy.php`, `RetentionPolicy.php` |
| Store buying and selling | Ten items in four shops, no turn cost | `app/Domain/Store/` |
| Repeat-request protection | A repeated request returns the original receipt | All action services |
| Audit ledger | Every change recorded and cannot be edited | `LedgerAudit.php` |

## Partly built

| Feature | Built | Missing |
|---|---|---|
| Accounts | Login rules, local account creation | Pages, public registration, recovery, email |
| Rounds | Schedule, registration, state changes | Live rounds, and closing a round that has players |
| Net worth | Cash and six assets | Weapons, beverages, bank, properties; flagged as incomplete |
| Equipment | Ownership and coverage | Any effect in combat |
| Combat | Target list, eligibility, 2-turn charge, history | Outcomes, losses, loot, protection, reports |
| Alliances | Create, join, leave, invite, remove, enemy list, private view, 20-member limit | See below |
| Balance configuration | Rules are versioned and fingerprinted | Changing a value still needs code and database changes |

## Missing

| Brief section | Missing features |
|---|---|
| Core | Character creation, bank, organization management, vehicle use, territory, espionage, sabotage, defence management |
| Turns | Player-facing turn history; one-click spending of all turns |
| Economy | Properties, business investments, bank balances, recovery for bankrupt players, wealth transfers |
| Specializations | All six character types |
| Combat | Every outcome: attacks, robbery, disruption, sabotage, retaliation, protection, anti-farming |
| Alliances | Applications, custom tags, officer ranks, permissions, treasury, contributions, messages, announcements, diplomacy, wars, peace, rankings, war history |
| Interface | Every gameplay page, status bar, navigation, mobile layout, icons |
| Multiplayer | Messages, forums, rankings, hall of fame, achievements, end-of-round statistics, returning-player support |
| Administration | Every feature listed in the brief |
| Operations | Backups, restore procedure, production deployment, monitoring |

## Broken or incomplete

Ordered by importance. File references are to the audited commit.

| ID | Severity | Problem | Evidence |
|---|---|---|---|
| B-01 | High | **Gameplay cannot run live.** Services require a test host and database name, and database triggers repeat the check | `RulesetStore.php:134`; `streetsempire_test` appears on 49 lines in `app` and `database` |
| B-02 | High | **Vulnerable dependencies**: 31 advisories, 8 high, reported since the last acceptance run on 12 December | `composer audit --locked` |
| B-03 | High | **Simultaneous logins are refused.** One lock covers the whole site, and a player who misses it is told the login failed | `AuthenticationService.php`; 7 of 8 refused in each of 3 trials |
| B-04 | High | **A round with players can never finish.** The final step requires zero registrations | `RoundService.php`, `se_round_guard` |
| B-05 | High | **Every action re-reads the player's full history, twice.** Cost grows with play | `LedgerReader.php`; 16 ms rising to 42 ms at 2,000 events |
| B-06 | High | **Departures only happen if the player asks for them.** Used live as written, nobody would trigger the penalty | `RetentionService::checkpoint` has no automatic caller |
| B-07 | Medium | **Cutting payout from 35% to 25% has no cost** and gives 15% more income | [Formula inventory](02-formula-inventory.md#balance-problems) |
| B-08 | Medium | **Balance values are copied into database triggers**, so tuning needs a migration | Prices and payout reference in migration `000011` |
| B-09 | Medium | **Anyone can lock a player out** for up to 15 minutes with 5 wrong passwords | `ACCOUNT_FAILURE_LIMIT` |
| B-10 | Medium | **Concurrency is not tested in the repository.** Purchases passed in this audit; other actions are unproven | v0.5F.1 acceptance record |
| B-11 | Low | Version labels disagree: `VERSION` and the landing page say v0.0J, the README said v0.5E, the work is at v0.5F.1 | README corrected in this audit |
