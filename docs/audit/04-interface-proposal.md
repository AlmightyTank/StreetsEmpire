# Interface proposal

Open [the mockup](mockups/earn-money.html) in a browser. It shows one page with sample data and does not work as a game. The layout and icons are original.

## Layout

- **Status bar** at the top of every page: player, turns and countdown, cash, bank, net worth, crew, offence, defence, rank, messages, alerts.
- **Navigation** on the left, always visible: the 19 links in the brief, in five groups.
- **Content** on the right: a heading, a short form, then tables.
- **Phones**: the status bar becomes two columns and the navigation folds into a Menu button. Every action stays available.

| Group | Pages |
|---|---|
| Empire | Headquarters, Organization, Earn Money, Recruit, Bank |
| Trade | Store, Equipment, Properties |
| Conflict | Attack, Intelligence, Alliances |
| Community | Rankings, Messages, Forums, News |
| Account | Statistics, Help, Settings, Logout |

## Style

| Use | Colour | Lowest contrast on panels |
|---|---|---:|
| Page / panel / heading bar | `#1b1b1b` / `#222222` / `#383838` | - |
| Text | `#dcdcdc` | 8.6 |
| Secondary text | `#a5a5a5` | 4.8 |
| Links | `#9fc0e8` | 6.2 |
| Money | `#e6c04a` | 6.7 |
| Gains | `#6fcf6f` | 6.0 |
| Losses | `#ff8080` | 4.8 |

All exceed the 4.5 accessibility minimum. Gains and losses also carry a plus or minus sign, so colour is never the only signal.

- Verdana or Arial, 12px on desktop and 14px on phones. No downloaded fonts.
- One-pixel borders and square corners. No gradients, shadows or animation.
- Icons are 8x8 pixel drawings in a single colour.

## Behaviour

- Pages are rendered on the server and work without JavaScript. A small script updates the turn countdown for display only.
- Every action is a form that redirects to its result, so refreshing cannot repeat it.
- **Results explain themselves.** Each line shows the change, the new total and the reason. This suits the genre and makes the formulas learnable.
- Unfinished pages are left out of the navigation. They are never shown as placeholders.
- Target: at most 50 KB per page, excluding player-written content.

This replaces the black and purple palette and the two-sidebar layout in [v0.0G](../pw5-reconstruction/v0.0G-interface-visual-identity.md), subject to decision D-04. Its accessibility and form rules still apply.
