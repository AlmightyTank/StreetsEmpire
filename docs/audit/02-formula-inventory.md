# Formula inventory

Money is stored in whole cents and all division rounds down. Values come from the owner-approved "RC1" ruleset, which is provisional. These formulas are a reconstruction, not recovered original code.

## Implemented economy formulas

| System | Formula |
|---|---|
| Turns | `min(200, turns + 2 x full 10-minute intervals)`. Turns above 200 are lost. Empty to full takes 16 h 40 m |
| Bonuses | +6 after 6 hours away, +5 per poll vote, both limited by the 200 maximum |
| Gross income | `crew x turns x $2.50` |
| Payout | `crew share = gross x payout% / 100`; the player keeps the rest |
| Recruiting, per turn | 52% chance of one crew member, and separately 15% chance of one enforcer |
| Production | `enforcers x turns x enforcer morale / 100` goods |
| Upkeep | 0.10 supplies and 0.10 goods per crew-turn, 0.10 beverages per enforcer-turn. Fractions carry over; shortages do not become debt |
| Crew morale | Lowest of: `payout / 35%`, supplies against 10 per crew, goods against 1 per crew. Each is limited to 100 |
| Enforcer morale | `100 - enforcers without a beverage - enforcers without a weapon`, minimum 0 |
| Departures | `population x (70 - morale) / 1400` when morale is below 70: at most 5% per 12 hours |
| Partial net worth | `cash + 2000 x crew + 750 x enforcers + 0.10 x supplies + 3 x goods + 5 x medicine + 3000 x vehicles` |

### Store prices

| Item | Buy | Sell | Item | Buy | Sell |
|---|---:|---:|---|---:|---:|
| Supplies | $1 | - | Tier I weapon | $250 | $188 |
| Medicine | $20 | - | Tier II weapon | $1,250 | $398 |
| Beverages | $2 | - | Tier III weapon | $2,500 | $1,875 |
| Enforcer | $1,000 | - | Tier IV weapon | $5,500 | $4,125 |
| Trade goods | $10 | $3 | Vehicle | $5,000 | $3,000 |

The Tier II resale price is copied from the historical source and looks like a misprint. Other weapons resell at 75%, which would be $938.

## Implemented combat formulas

None that decide a result. An attack costs 2 turns, needs at least one vehicle and returns `TEST_NO_EFFECT`. Weapon tiers, strength, losses, loot, range and protection have no values.

The previous game does have a tuned model, useful as a starting point:

- Attack = `13 x fighters + 9 x armed firepower + 2 x lieutenants + 0.9 x morale`
- Defence = `14 x fighters + 9 x armed firepower + 3 x lieutenants + 1.0 x morale`
- Repeat victories over the same target earn less, protection grows with each hit taken, and large players cannot attack much smaller ones.

## Balance problems

These follow from the formulas and must be settled before live play.

| ID | Problem | Working |
|---|---|---|
| F-01 | **25% payout is better than 35%.** Morale becomes 71, still above the departure threshold, and crew morale does not affect income | 1,000 crew over 100 turns keeps $187,500 instead of $162,500 |
| F-02 | **Even 1% payout costs little** if departures stay optional (B-06) | Same case keeps $247,500 |
| F-03 | **Recruiting dominates the early game.** One scouting turn adds about $1,152 of net worth whatever the player's size | `0.52 x $2,000 + 0.15 x $750`; income matches that only at about 709 crew |
| F-04 | **Five districts, one outcome.** The choice means nothing | `ScoutPolicy::recruit` checks the district name but does not vary the odds |
| F-05 | **Few ways to spend late in a round.** Nothing here absorbs growing cash except weapons and enforcers | Earlier simulations report median worth of $8 million to $17 million after 28 days |
| F-06 | **Medicine does nothing** but can be bought | `RetentionPolicy::recoveryAllowed` always returns false |

## Proposed forms for missing systems

These are shapes for discussion, not approved values. Each needs simulation before use.

| System | Proposed form | Reason |
|---|---|---|
| Fair pay | Multiply income by a crew-morale factor, such as `(50 + morale / 2) / 100` | Makes low payout a real trade-off |
| Departures | Settle automatically at the next action after each 12-hour boundary | Removes the option to skip them |
| Fighting strength | Best weapons go to fighters first: `sum(armed fighters x tier weight) x morale factor x character factor` | One function for display, targeting and results |
| Win chance | `A^k / (A^k + D^k)`, limited to 5% to 95% | Strength matters, upsets stay possible |
| Loot | `min(share of cash on hand, carrying capacity) x 0.7^(recent wins over this target)` | Makes repeat farming pointless |
| Attack range | Target must be worth at least a set share of the attacker | Protects smaller players |
| Bank | Safe from robbery, with a deposit fee and daily limit, and **no interest** | Interest would create unlimited money |
| Properties | Price rises with each one owned: `base x growth^owned` | Provides the late-game spending that is missing |
| Net worth | Price every asset, including weapons and bank, below its purchase price | Buying must not raise rank for free |
| Character types | Each has at least one bonus and one penalty; simulate every pairing | Prevents a single best choice |
