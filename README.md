# Verbal Chess puzzles

The puzzle files for [Verbal Chess](https://verbalchess.github.io/)'s Puzzles,
Puzzle Visualization, Timed Puzzles and Blindfold Puzzles, published at
<https://verbalchess.github.io/puzzles/>.

They are built from the [Lichess puzzle database](https://database.lichess.org/#puzzles),
which Lichess releases under CC0, by `cli_build_puzzles.php`. The files are not
kept in this repo: the **Build and publish the puzzles** workflow (Actions tab →
Run workflow) publishes them to GitHub Pages.

The workflow keeps the puzzle files it last built as `puzzles.tar.zst` on the release
tagged `puzzles`, and an ordinary run publishes those again, with the exercises and
endgames below. That takes a couple of minutes and leaves the puzzles exactly as they
were. To pick up new puzzles, about every six months, tick **Rebuild the puzzles** when
running it: it downloads the database, builds the files (about 15 minutes) and saves
them for the runs after it. The first run with nothing saved builds them too.

## What is kept

A puzzle is skipped when its rating deviation is 110 or more (its rating hasn't
settled) or its popularity is under 70, as Lichess recommends for avoiding
wrongly rated puzzles. Both can be changed when running the workflow. The
workflow stops before publishing if the files would come too close to GitHub
Pages' 1 GB limit.

## The files

- `index.json`: the categories, the openings, how many puzzles each category has
  in each 100-point rating band, and the build date (`built`).
- `bands/<band>/<n>.json`: every puzzle rated `band` to `band + 99`, shuffled,
  5,000 to a file.
- `categories/<category>/<band>/<n>.json`: the same for each category with
  fewer than 1% of the puzzles, so they can be found without reading every band.

Each puzzle is `[id, fen, moves, rating, [themes], [openings], pieces]`: the
position before the opponent's move, the moves in UCI (the opponent's, then the
solution), indexes into `index.json`'s theme and opening lists, and the number of
pieces after the opponent's move. `puzzle_openings.txt` lists the openings that
become categories.

The app keeps each file on the device once it has been downloaded, so puzzles
work offline in rating ranges already played. The build date is on every file
address, so a new build's files never mix with an old one's.

## Exercises

The files for Verbal Chess's Exercises (Learn & My Games: Their Threats, Count
Them, ...) are published here too, under `exercises/`. They come from real
Lichess games run through Stockfish, which takes a day on a fast computer, so
they aren't built by the workflow: they're made with verbalchess.github.io's
`scripts/forcing_positions.py` (and `rate_positions.py`), packed by
`scripts/build_exercises.py`, and attached as `exercises.tar.gz` to this repo's
release tagged `exercises`:

    python3 scripts/build_exercises.py ~/forcing_rated --out ~/exercises_site
    tar -czf exercises.tar.gz -C ~/exercises_site .

then on GitHub: Releases, the `exercises` release (the first time: Draft a new
release, tag `exercises`), and attach the file, replacing the old one. Then run
the workflow, which publishes the puzzles and the exercises together. A run
without the release publishes the puzzles alone, with a warning.

`exercises/index.json` lists each bucket's positions by 100-point rating band;
`exercises/<bucket>/<band>/<n>.json` holds them, 200 to a file.

## Licence

The puzzle data is CC0 (Lichess). The build script is MIT, © Henry Feldman.

## Endgames

The Endgame Trainer's positions (Learn & My Games > Endgame Trainer) are published under
`endgames/` the same way. They are real endgames from Lichess rapid and classical games,
judged by the Syzygy tablebases (6 men or fewer) or Stockfish: made on a computer with
Stockfish by verbalchess.github.io's `scripts/endgame_positions.py`, packed by
`scripts/build_endgames.py`, and attached as `endgames.tar.gz` to this repo's release
tagged `endgames`:

    python3 scripts/build_endgames.py ~/endgames --out ~/endgames_site
    tar -czf endgames.tar.gz -C ~/endgames_site .

then attach it to the `endgames` release (the first time: Draft a new release, tag
`endgames`) and run the workflow.

`endgames/index.json` lists each family (pawn, rook, minor, queen, mixed, complex) by
level (novice to master), with how many positions each has and how often the real players
managed them; `endgames/<family>/<level>/<n>.json` holds them, 250 to a file.
