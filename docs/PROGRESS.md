# Progress tracker

Update this file with every slice. Criteria are in the [roadmap](ROADMAP.md).

- **Current version:** v0.5F.1, rules engine only. Not playable.
- **Next slice:** v0.0M, container images, then v0.1F
- **Estimated completion:** 22% ([method](audit/README.md#completion-estimate))
- **Waiting on the owner:** confirmation of D-05 and D-06 in the [audit](audit/README.md#decisions)

| Milestone | Finished, rules only | Remaining | Complete |
|---|---|---|---:|
| v0.0 Planning and architecture | A to L, audit | M | 95% |
| v0.1 Accounts and player foundation | A to E | F to I | 45% |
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
| B-01 | Gameplay limited to the test database | v0.1F |
| B-04 | Rounds with players cannot finish | v0.7C |
| B-05 | Actions slow down as history grows | v0.2G |
| B-06 | Departures are optional | v0.2I |
| B-07 | Lower payout has no cost | v0.2I |
| B-08 | Balance values fixed in triggers | v0.1F, v0.2G |
| B-09 | Strangers can lock an account | v0.1F |
| B-12 | Container images fail the vulnerability scan | v0.0M |

Fixed in v0.0L: B-02 (dependencies), B-03 (logins), B-10 (concurrency tests), B-11 (version labels).

## Log

| Date | Entry |
|---|---|
| 2026-12-27 | v0.0L baseline repair: [results](development/v0.0L-baseline-repair.md). 41 tests pass. Image scan run, fails |
| 2026-12-27 | Repository audit, revised roadmap and interface mockup. No code changed |
| 2026-12-12 | v0.5F.1 local acceptance run, blocked on concurrency tests and image scan |
