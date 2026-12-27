# RookeryList art

All artwork here is original, made for RookeryList (BSD-3-Clause like the rest of the repo).
**Everything is kept on purpose, demos and rejected ideas too**: the maintainer asked that no art be thrown
away, because an idea that didn't fit one place may fit another.

| File | What it is |
|---|---|
| `../../public/assets/img/icon.svg` | **In use (v0.5.5)**: app icon (round-4 A + v8 crest). |
| `../../public/assets/img/art-rising.svg` | **In use (v0.5.5)**: sign-in, invite and join screens (round-4 B3 + v8 crest). |
| `../../public/assets/img/*.png` | **In use (v0.5.7)**: PNG copies rendered from icon.svg for Android/iPhone home screens: `icon-192/512` (rounded, transparent corners), `icon-maskable-192/512` and `apple-touch-icon` (full-bleed square). |
| `icon-maskable.svg` | Source of the maskable/full-bleed PNGs: square background, artwork in the inner 80% safe zone so launchers can crop to any shape. `concepts/2026-11-26-maskable-check.png` shows it cropped as a circle and a squircle. |
| `penguin-classic.svg` | The first app icon (2026-11-22 until the final logo): a friendly crested penguin with a check on its belly. The maintainer grew fond of it; may be reused (mascot, empty states). |

## Final logo direction (decided 2026-11-23)

A Macaroni penguin in phoenix style, rising from ashes and fire: RookeryList rising from Microsoft To Do's
shutdown. The yellow-orange crest becomes flame-like feathers. It must still read clearly as a small app icon.

## Concepts (`concepts/`)

Round 1 (2026-11-26), three rough directions:
- `round1-a-classic-flame`: the classic penguin, crest turned to flame, ember glow. **Chosen for the app icon.**
- `round1-b-rising`: flame wings raised, rising from an ember line. **Chosen for larger artwork** (sign-in, About).
- `round1-c-crest`: head only, big flame crest. Boldest at 16 px, but looked stern and lost the check.

Round 2 (2026-11-26), refining A and B (`round2-sheet.png` shows each at 256 → 16 px, on light and dark):
- `round2-a2-classic-flame`: friendly face back (white face patch, eyes with highlights), Macaroni bill
  (orange-red, pink at the base), two-tone flame crest meeting at the forehead, sparks.
- `round2-a3-flippers-up`: A2 with raised, flame-tipped flippers (hint of rising). Reads a bit like horns small.
- `round2-b2-rising`: full phoenix with three-layer flame wings and an ash pile. Too crowded: wings and crest merge.
- `round2-b3-rising`: B2 with smaller penguin, wings spread wide, ash pile visible.

Round 3 (2026-11-26), the crest ("haircut"). The maintainer: the A2 flames looked like a toupee, not a
Macaroni crest. Real Macaroni plumes start low at the center of the forehead, arch over the eyes and trail
back past the sides of the head. All on the A2 body/face (`round3-crest-sheet.png`):
- `v1-brows`, `v2-long`, `v3-brows-centre`: flame brows sweeping out from the center. Read as **antlers** /
  a handlebar moustache on the forehead: stiff, floating above the head.
- `v4-hugging`, `v5-feathery`: band along the head with flame tips at the sides. Read as a **sweatband**.
- `v6-parted`, `v7-parted-full`: parted fringe falling down the sides. Read as a **wig** / headphones: hair,
  not a crest.
- `v8-arched`, `v9-wispy`: slim plumes from a center point, arched over the eyes, trailing past the head.
  **First ones that read as a Macaroni crest**; v9 (longer, wispier ends) closest to the real bird.

Round 4 (2026-11-26): the maintainer chose **v8** (the real bird's plumes lie closer to the head than v9's).
Two versions, as decided in round 1:
- `round4-icon-a-v8`: **app icon**: classic body, check on the belly, v8 flame crest, ember glow, sparks.
- `round4-art-b3-v8`: **large artwork** (sign-in, About): B3 wings spread from ashes, same face and v8 crest.
