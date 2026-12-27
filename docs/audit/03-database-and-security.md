# Database and security review

## Database architecture

PostgreSQL 18, 21 migrations, 33 tables excluding Laravel's own migration table.

| Group | Tables | Purpose |
|---|---:|---|
| Framework | 5 | Sessions, cache, jobs |
| Identity | 4 | Accounts, sessions, login limits, login history |
| Rules and rounds | 4 | Versioned rules, approvals, rounds, registrations |
| Empire state | 2 | Current balances and inventory |
| Empire ledger | 2 | Every event and every change |
| Action receipts | 9 | One table per action type |
| Encounters | 1 | Recorded attacks |
| Alliances | 6 | Membership, invitations, removals, visibility |

### Strengths

- Current balances and permanent history are stored separately and checked against each other.
- The database itself rejects negative amounts, edited history and mismatched rounds.
- Rows are locked in a consistent order, and each update checks the expected revision.
- Money uses whole cents with overflow checks.

### Weaknesses

| ID | Problem | Recommendation |
|---|---|---|
| DB-01 | **Full history replay on every action** (B-05), while the player's rows are locked. Attacks also replay the target | Check only the new event during play. Store a verified checkpoint and run the full replay as a scheduled job |
| DB-02 | **Game formulas are duplicated in triggers** (B-08) | Keep structural checks in the database. Keep formulas in PHP, reading values from the round's rules |
| DB-03 | **Triggers only accept the test database** (B-01) | Replace with a check on the round's rule type, using a new migration |
| DB-04 | **Fixed limits**: the 200-turn maximum and the single starting city are table constraints | Move them into the round's rules |
| DB-05 | **A new receipt table for every action** | Use one general receipt table for new actions; keep existing tables |
| DB-06 | **Trigger functions rewritten repeatedly**, one of them 16 times counting rollbacks | Stop at the current set; make later changes additive |
| DB-07 | **Alliance history replays the whole round** | Read current membership from its table; replay in a scheduled check |

The measured growth, with a payout change as the action on a local database:

| Events in history | 1 | 100 | 500 | 1,000 | 2,000 |
|---|---:|---:|---:|---:|---:|
| Time per action | 16 ms | 16 ms | 22 ms | 29 ms | 42 ms |

One purchase runs 53 queries. This is workable for a small beta but not for the 10,000-player target, and it penalises the most active players most.

## Security assessment

| Requirement | State | Notes |
|---|---|---|
| Password hashing | Good | Argon2id, constant work for unknown users |
| Parameterized queries | Good | No player input is joined into SQL in the code reviewed |
| XSS | Good so far | Templates escape output and a strict content policy is set. Little to attack yet |
| CSRF | Not yet applicable | No forms exist. Laravel's protection applies once they do |
| Secure sessions | Good | Encrypted, HTTP-only, rotated at login, revocable |
| Transactions | Good | Every action is atomic |
| Concurrency | Partly proven | Purchases tested in this audit; others not |
| Repeat requests | Good | Tested on a database for purchases |
| Audit trail | Good for players | None for staff, because there are no staff tools |
| Rate limiting | Login only | No limit on game actions, registration or messages |
| Permissions | Minimal | Alliance founder and member only. No staff roles |
| Dependencies | **Failing** | 31 advisories; a routine update clears them |
| Backup and recovery | **Missing** | No scripts or procedure |
| Production setup | **Missing** | The container is for development only |

### Actions, in order

1. **Update dependencies** (B-02). Tested in a scratch copy: no advisories remain and all 34 tests pass.
2. **Replace the site-wide login lock** (B-03) with a small number of parallel slots, and tell the player the server is busy rather than that the login failed.
3. **Soften account lockout** (B-09). Slow down repeated failures by address and account together, so a stranger cannot lock someone out.
4. **Count only failed logins per address**, or raise the limit. The current 30 attempts per 15 minutes includes successes and would affect shared networks.
5. **Add limits for registration, actions and messages** when each is introduced.
6. **Write and rehearse a backup and restore procedure** before any beta.
7. **Scan the container images.** This has never been completed.

No secrets were found in the tracked files reviewed. The repository is public, so all rules and formulas are visible to players.
