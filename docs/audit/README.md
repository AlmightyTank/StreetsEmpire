# Repository audit

Date: 2026-12-27. Audited commit: `ed8accc` on `foundation/v0.0j-repository`.
This audit changes documentation only. No gameplay code, schema or dependency was changed.

## Summary

**There is no playable game on the current codebase yet.** The reboot has a well-tested rules engine and database, but no page a player can use. Only a landing page and two health checks are served; every other URL returns 404. All gameplay services refuse to run outside a test database, by design.

**Estimated completion against the project brief: about 22%.** Player-usable features: 0%. The method is [below](#completion-estimate).

| Area | State |
|---|---|
| Rules for turns, income, recruiting, production, upkeep, store | Working and tested, test database only |
| Combat | Records an attack and charges 2 turns. The outcome is always "no effect" |
| Alliances | Membership, invitations, removal and history work. No treasury, ranks, diplomacy or war |
| Bank, properties, character types, territory, espionage | Not started |
| Messages, forums, rankings, seasons, admin panel | Not started |
| Game interface | Not started. A [mockup](mockups/earn-money.html) is included with this audit |

### Documents

1. [Feature inventory](01-feature-inventory.md): complete, missing and broken features
2. [Formula inventory](02-formula-inventory.md): economy and combat formulas, with balance problems found
3. [Database and security review](03-database-and-security.md)
4. [Interface proposal](04-interface-proposal.md)
5. [Roadmap and acceptance criteria](../ROADMAP.md)
6. [Progress tracker](../PROGRESS.md)

## What is in the repository

| Branch | Contents | Status |
|---|---|---|
| `main` | Planning documents v0.0A to v0.0I | 51 commits behind the real work |
| `foundation/v0.0j-repository` | PHP 8.5 / Laravel 13 / PostgreSQL 18 code, slices v0.0J to v0.5F.1 | **Active line** |
| `archive/legacy-streetsempire` | Previous game: ASP.NET Core and React, v0.3.2 | Retired by the owner's reboot decision |
| `claude/website-redesign-mobile-desktop-pnstr6` | 13 unmerged commits restyling the previous game | Superseded by the reboot |
| `docs/pw5-reconstruction-v0.0a` | Early planning documents | Its planning content is in `main` |

There are no open pull requests or issues. Pull requests 1 to 8 are merged and all belong to the previous game.

The previous game is far more complete than the reboot. It has working combat, territory, alliances with wars, a bank, seasons and an admin panel. It has no player character types and no discussion forums, and its interface is a modern single-page app. Its 311 tests still pass. It is the best available source of design lessons, even though its code is not being reused.

## What was run

| Check | Result |
|---|---|
| 33 offline rule suites | All pass |
| PHPUnit on PHP 8.5.13, Laravel 13.46.0, PostgreSQL 18.7 | 34 tests, 890 assertions, all pass |
| PHP syntax check | Clean |
| Dependency audit | **Fails: 31 advisories, 8 rated high** |
| Same tests after a trial dependency update | All pass, no advisories left (update not committed) |
| Simultaneous purchases, 4 workers, 6 trials | Correct: one purchase per trial, repeats return the original receipt |
| Simultaneous correct logins, 8 workers, 3 trials | **Fails: 7 of 8 refused each time** |
| Action speed as a player's history grows | **Slows steadily: 16 ms at 1 event, 42 ms at 2,000** |
| Previous game's test program | 311 pass, 0 fail |

Not run: container image vulnerability scan (Trivy is not installed here), rollback of migrations on a populated database, load tests, and concurrency tests for anything except purchases and logins.

## Decisions

The brief and the older documents disagreed. **The owner confirmed D-01, D-02 and D-04 on 2026-12-27.** D-03 follows from D-02. The owner confirmed D-05 and approved the first merge into `main` (D-06) later the same day. Later merges into `main` still need approval.

| ID | Question | Answer |
|---|---|---|
| D-01 | The existing specification demands a faithful 1:1 recreation and forbids banks, properties and invented formulas. The brief asks for original formulas and includes both. Which rules? | **The brief.** Keep the historical research as reference. This also unblocks most of the 79 rule values now held empty for lack of historical evidence |
| D-02 | Continue the PHP reboot, or return to the previous game? | **Continue the reboot.** It is the owner's recorded decision, suits server-rendered pages and has stronger data integrity. The cost is rebuilding features the old game already had |
| D-03 | The brief suggests TypeScript only when starting from scratch. | **Keep PHP and Laravel** |
| D-04 | The existing design is black with purple panels; the brief asks for dark charcoal and gold. | **Charcoal and gold**, as in the mockup |
| D-05 | The old roadmap uses v0.6 for travel; the brief uses it for messaging. | **Use the brief's numbering.** Completed slice names stay unchanged. Cities move into territory work in v0.4 |
| D-06 | `main` holds no code. | **Merge the foundation branch once v0.0L passes** |

## Completion estimate

Weights reflect my judgement of the relative work in each milestone. "Done" means progress towards that milestone's acceptance criteria. Rules that only run in a test database earn partial credit. Treat the total as accurate to within about five points.

| Milestone | Weight | Done | Points |
|---|---:|---:|---:|
| v0.0 Planning and architecture | 5 | 90% | 4.50 |
| v0.1 Accounts and player foundation | 6 | 45% | 2.70 |
| v0.2 Turns and economy | 12 | 40% | 4.80 |
| v0.3 Store, equipment and valuation | 8 | 40% | 3.20 |
| v0.4 Combat | 14 | 15% | 2.10 |
| v0.5 Alliances and diplomacy | 11 | 25% | 2.75 |
| v0.6 Messaging and forums | 9 | 0% | 0.00 |
| v0.7 Rankings and seasons | 9 | 10% | 0.90 |
| v0.8 Classic interface | 10 | 2% | 0.20 |
| v0.9 Administration, balance, security | 9 | 5% | 0.45 |
| v0.10 Integration and performance tests | 4 | 10% | 0.40 |
| v0.11 Closed beta | 2 | 0% | 0.00 |
| v0.12 Release preparation | 1 | 0% | 0.00 |
| **Total** | **100** | | **22.0** |

## Recommended next slice

> Completed on 2026-12-27: see [v0.0L results](../development/v0.0L-baseline-repair.md). The findings above describe the code before that slice.

**v0.0L, baseline repair.** It is small, adds no gameplay, and leaves a codebase that is safe to merge into `main`:

1. Update dependencies to clear the 31 advisories.
2. Fix the login refusal under simultaneous use.
3. Add the missing concurrency test harness to the repository.
4. Test that migrations refuse to roll back over existing data.
5. Record decisions D-01 to D-06.

After it, **v0.1F** puts registration, login and a live round in front of a player for the first time. Building more rules before that would repeat the current problem: a deep engine nobody can play. Criteria for both are in the [roadmap](../ROADMAP.md).
