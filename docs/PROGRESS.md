# Progress tracker

Update this file with every slice. Criteria are in the [roadmap](ROADMAP.md).

- **Current version:** v0.5F.1 rules engine, plus live accounts and rounds. Visitors can register, join a round with a named empire and a character type, and see it; there are no actions yet.
- **Next slice:** v0.2G, fast ledger, then v0.2H, the first playable actions. v0.1I follows the playable core
- **Estimated completion:** 25% ([method](audit/README.md#completion-estimate))
- **Waiting on the owner:** approval of the [character types](development/v0.1H-characters.md#the-types-are-a-draft)

| Milestone | Finished, rules only | Remaining | Complete |
|---|---|---|---:|
| v0.0 Planning and architecture | All | None | 100% |
| v0.1 Accounts and player foundation | A to E; F, G and H are live | I | 85% |
| v0.2 Turns and economy | A to F | G to K | 40% |
| v0.3 Store, equipment and valuation | A to F | G to I | 40% |
| v0.4 Combat and competition | A to F, no combat results | G to M | 15% |
| v0.5 Alliances and diplomacy | A to F | G to M | 25% |
| v0.6 Messaging, forums and social | - | A to D | 0% |
| v0.7 Rankings, seasons and records | Round states only | A to F | 10% |
| v0.8 Classic browser interface | Mockup only | A to D | 2% |
| v0.9 Administration and security | - | A to G | 5% |
| v0.10 Integration and performance | Offline simulations | A to C | 10% |
| v0.11 Closed beta | - | A, B | 0% |
| v0.12 Release preparation | - | A, B | 0% |

"Rules only" means tested logic with no page a player can use.

## Open problems

| ID | Problem | Fixed in |
|---|---|---|
| B-01 | Gameplay limited to the test database. Accounts, rounds and empires are now live; actions are not | v0.2G |
| B-04 | Rounds with players cannot finish | v0.7C |
| B-05 | Actions slow down as history grows | v0.2G |
| B-06 | Departures are optional | v0.2I |
| B-07 | Lower payout has no cost | v0.2I |
| B-08 | Balance values fixed in triggers. Live rules now hold turn and starting values; prices do not | v0.2G |

Fixed in v0.0L: B-02 (dependencies), B-03 (logins), B-10 (concurrency tests), B-11 (version labels). Fixed in v0.0M: B-12 (container image scan). Fixed in v0.1F: B-09 (one stranger locking an account).

## Log

| Date | Entry |
|---|---|
| 2026-12-28 | v0.1H characters: [results](development/v0.1H-characters.md). 70 tests pass. v0.1G merged into `main` |
| 2026-12-27 | v0.1G join a round: [results](development/v0.1G-join-round.md). First player-owned empires. 62 tests pass |
| 2026-12-27 | Foundation, v0.0M and v0.1F merged into `main` with every check passing |
| 2026-12-27 | v0.1F live accounts: [results](development/v0.1F-live-accounts.md). First usable pages. 51 tests pass |
| 2026-12-27 | v0.0M container images: [results](development/v0.0M-container-images.md) |
| 2026-12-27 | v0.0L baseline repair: [results](development/v0.0L-baseline-repair.md). 41 tests pass. Image scan run, fails |
| 2026-12-27 | Repository audit, revised roadmap and interface mockup. No code changed |
| 2026-12-12 | v0.5F.1 local acceptance run, blocked on concurrency tests and image scan |
