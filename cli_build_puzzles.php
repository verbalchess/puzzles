<?php
// Builds the puzzle files for Verbal Chess's puzzle exercises (both the
// standalone and server versions choose and play puzzles on the device), from
// the Lichess puzzle database (CC0): https://database.lichess.org/#puzzles
// Command line only; progress and statistics go to the screen.
//
//   zstd -dc lichess_db_puzzle.csv.zst | php cli_build_puzzles.php - puzzle_openings.txt puzzles
//   php cli_build_puzzles.php lichess_db_puzzle.csv puzzle_openings.txt puzzles [min_popularity=70] [max_deviation=110] [chunk=5000] [rare_percent=1]
//
// puzzle_openings.txt: the opening categories, one Lichess opening tag per line
// (as in the CSV's OpeningTags column, e.g. Sicilian_Defense; capitals don't
// matter); "-" for none. Blank lines and # comments are skipped.
//
// Categories, as ChessVis has them (the player picks one at a time):
//   every Lichess theme (mateIn2, fork, ...), each opening in the list, and
//   pieces3 .. pieces32 (the pieces in the position the player sees, after the
//   opponent's first move).
// A puzzle is found either by filtering the rating band's chunks, or, for a
// category with fewer than rare_percent of all puzzles, from its own chunks.
//
// The output folder (published as the verbalchess/puzzles repo, so the app
// reads it from verbalchess.github.io/puzzles/):
//   index.json   { "v":1, "built":"2026-12-10", "total":n, "chunk":5000,
//                  "themes":[...], "openings":[...],          (what the indexes in a puzzle mean)
//                  "counts":{ "<category>":n, ... },          (every category, for the lists)
//                  "band_counts":{ "1200":n, ... },           (puzzles per band)
//                  "category_band_counts":{ "<category>":{ "1200":n, ... }, ... },  (for "how many fit")
//                  "bands":{ "1200":<chunks>, ... },
//                  "categories":{ "<category>":{ "1200":<chunks>, ... }, ... } }   (the rare ones)
//   bands/<band>/<n>.json                  every puzzle rated band .. band+99, shuffled, <chunk> to a file
//   categories/<category>/<band>/<n>.json  the same, only that category's puzzles
// Each file: { "v":1, "puzzles": [ [id, fen, moves, rating, [themes], [openings], pieces], ... ] }
//   fen      the position before the opponent's move (the first of moves), as Lichess gives it
//   moves    UCI, space separated: the opponent's move, then the solution
//   themes, openings  indexes into index.json's lists
//   pieces   the pieces in the position the player sees

if (php_sapi_name() != 'cli')
	exit("command line only\n");

ini_set("memory_limit", "2048M");     // the largest rating band is shuffled in memory

if ($argc < 4) {
	fwrite(STDERR, "usage: php cli_build_puzzles.php <lichess_db_puzzle.csv or -> <openings.txt or -> <folder> [min_popularity] [max_deviation] [chunk] [rare_percent]\n");
	exit(1);
}
$csv_file = $argv[1];
$openings_file = $argv[2];
$folder = rtrim($argv[3], "/");
// Lichess's advice for puzzles that are wrongly rated: skip those whose rating
// isn't settled yet (deviation 110 or more) or that players don't like (popularity under 70)
$min_popularity = isset($argv[4]) ? intval($argv[4]) : 70;
$max_deviation = isset($argv[5]) ? intval($argv[5]) : 110;
$chunk = isset($argv[6]) ? max(100, intval($argv[6])) : 5000;
$rare_percent = isset($argv[7]) ? floatval($argv[7]) : 1.0;

// ---- the opening tags to keep: lower case => [index, the name as listed]
$openings = array();
$opening_names = array();
if ($openings_file != "-") {
	foreach (file($openings_file, FILE_IGNORE_NEW_LINES) as $line) {
		$line = trim(preg_replace('/#.*$/', '', $line));
		if ($line != "" && !isset($openings[strtolower($line)])) {
			$openings[strtolower($line)] = count($opening_names);
			$opening_names[] = $line;
		}
	}
}
fwrite(STDERR, count($opening_names) . " opening categories\n");

// ---- pass 1: read, filter, and sort into a temporary file per rating band
$work = "$folder/.work";
if (!is_dir($work) && !mkdir($work, 0755, true))
	exit("cannot make $work\n");
foreach (glob("$work/*") as $old)
	unlink($old);

$in = ($csv_file == "-") ? STDIN : fopen($csv_file, "r");
if (!$in)
	exit("cannot read $csv_file\n");
$header = fgetcsv($in, 0, ",", '"', "");
$col = array_flip($header);
foreach (array("PuzzleId", "FEN", "Moves", "Rating", "Popularity", "RatingDeviation", "Themes") as $need)
	if (!isset($col[$need]))
		exit("the CSV has no $need column\n");

$themes = array();           // theme name => index, in order of first appearance
$hanging_pieces = 0;         // puzzles given our hangingPieces theme
$counts = array();           // category => puzzles kept
$band_category_counts = array();   // category => band => puzzles kept (for "how many puzzles fit")
$band_files = array();
$band_counts = array();
$read = 0;
$total = 0;
$dropped = array("popularity" => 0, "deviation" => 0, "bad" => 0, "underpromotion" => 0);

while (($row = fgetcsv($in, 0, ",", '"', "")) !== false) {
	$read++;
	if ($read % 500000 == 0)
		fwrite(STDERR, "$read read\n");
	if (count($row) < count($header) - 2) {
		$dropped["bad"]++;
		continue;
	}
	if (intval($row[$col["Popularity"]]) < $min_popularity) {
		$dropped["popularity"]++;
		continue;
	}
	if (intval($row[$col["RatingDeviation"]]) >= $max_deviation) {
		$dropped["deviation"]++;
		continue;
	}
	$id = $row[$col["PuzzleId"]];
	$fen = $row[$col["FEN"]];
	$moves = trim($row[$col["Moves"]]);
	$rating = intval($row[$col["Rating"]]);
	$pieces = pieces_after_first_move($fen, $moves);
	if ($pieces <= 0 || $moves == "") {
		$dropped["bad"]++;
		continue;
	}
	// promotions are always to a queen in the app (as in Play Computer), so a puzzle
	// whose answer promotes to anything else can't be solved: it's left out, and with
	// it the Underpromotion category
	if (underpromotes($moves)) {
		$dropped["underpromotion"]++;
		continue;
	}
	$categories = array("pieces$pieces");
	$theme_list = array();
	$row_themes = preg_split('/\s+/', trim($row[$col["Themes"]]), -1, PREG_SPLIT_NO_EMPTY);
	// our own theme: Hanging Pieces, the one-move puzzles whose answer takes a piece
	if (is_hanging_pieces($fen, $moves, $row_themes)) {
		$row_themes[] = "hangingPieces";
		$hanging_pieces++;
	}
	foreach ($row_themes as $theme) {
		if (!isset($themes[$theme]))
			$themes[$theme] = count($themes);
		$theme_list[] = $themes[$theme];
		$categories[] = $theme;
	}
	$opening_list = array();
	if (isset($col["OpeningTags"]) && isset($row[$col["OpeningTags"]]))
		foreach (preg_split('/\s+/', trim($row[$col["OpeningTags"]]), -1, PREG_SPLIT_NO_EMPTY) as $tag)
			if (isset($openings[strtolower($tag)]) && !in_array($openings[strtolower($tag)], $opening_list)) {
				$opening_list[] = $openings[strtolower($tag)];
				$categories[] = $opening_names[$openings[strtolower($tag)]];
			}
	$band = max(0, intval(floor($rating / 100)) * 100);
	foreach ($categories as $category) {
		$counts[$category] = (isset($counts[$category]) ? $counts[$category] : 0) + 1;
		$band_category_counts[$category][$band] = (isset($band_category_counts[$category][$band]) ? $band_category_counts[$category][$band] : 0) + 1;
	}
	$line = json_encode(array($id, $fen, $moves, $rating, $theme_list, $opening_list, $pieces), JSON_UNESCAPED_SLASHES);
	if (!isset($band_files[$band]))
		$band_files[$band] = fopen("$work/$band.jsonl", "w");
	fwrite($band_files[$band], implode(" ", $categories) . "\t" . $line . "\n");
	$band_counts[$band] = (isset($band_counts[$band]) ? $band_counts[$band] : 0) + 1;
	$total++;
}
foreach ($band_files as $f)
	fclose($f);
ksort($band_counts);

// the rare categories get their own files
$rare = array();
foreach ($counts as $category => $n)
	if ($n < $total * $rare_percent / 100)
		$rare[$category] = true;

// ---- pass 2: per band, shuffle and write the chunks (all, and per rare category)
foreach (array("bands", "categories") as $sub)
	if (is_dir("$folder/$sub"))
		remove_tree("$folder/$sub");
$index_bands = array();
$index_categories = array();
$bytes = 0;
$category_bytes = 0;
foreach (array_keys($band_counts) as $band) {
	$lines = file("$work/$band.jsonl", FILE_IGNORE_NEW_LINES);
	shuffle($lines);
	$all = array();
	$by_category = array();
	foreach ($lines as $line) {
		list($categories, $json) = explode("\t", $line, 2);
		$all[] = $json;
		foreach (explode(" ", $categories) as $category)
			if (isset($rare[$category]))
				$by_category[$category][] = $json;
	}
	unset($lines);
	$index_bands[$band] = write_chunks("$folder/bands/$band", $all, $chunk, $bytes);
	foreach ($by_category as $category => $list)
		$index_categories[$category][$band] = write_chunks("$folder/categories/$category/$band", $list, $chunk, $category_bytes);
	unlink("$work/$band.jsonl");
	fwrite(STDERR, sprintf("band %4d: %7d puzzles, %3d chunks\n", $band, count($all), $index_bands[$band]));
}
rmdir($work);
ksort($index_categories);
ksort($counts);
ksort($band_category_counts);
foreach ($band_category_counts as $category => $bands)
	ksort($band_category_counts[$category]);

$index = array("v" => 1, "built" => date("Y-m-d"), "total" => $total, "chunk" => $chunk,
               "themes" => array_keys($themes), "openings" => $opening_names, "counts" => $counts,
               "band_counts" => $band_counts, "category_band_counts" => $band_category_counts,
               "bands" => $index_bands, "categories" => $index_categories);
file_put_contents("$folder/index.json", json_encode($index, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

// ---- statistics
fwrite(STDERR, "\n$read read, $total kept; dropped: popularity < $min_popularity: {$dropped['popularity']}, " .
               "deviation >= $max_deviation: {$dropped['deviation']}, " .
               "answer promotes to other than a queen: {$dropped['underpromotion']}, unreadable: {$dropped['bad']}\n");
fwrite(STDERR, count($themes) . " themes: " . implode(" ", array_keys($themes)) . "\n");
fwrite(STDERR, "$hanging_pieces Hanging Pieces puzzles (one move, a capture, not mate)\n");
fwrite(STDERR, sprintf("%.1f MB in the bands, %.1f MB in %d category folders (under %s%% of puzzles); before compression\n",
                       $bytes / 1048576, $category_bytes / 1048576, count($index_categories), $rare_percent));
foreach ($opening_names as $name)
	if (!isset($counts[$name]))
		fwrite(STDERR, "opening never seen: $name\n");

// ---- helpers

// The FEN's board as square => piece ("e4" => "P")
function board_of_fen($fen)
{
	$board = array();
	$rank = 8;
	foreach (explode("/", explode(" ", $fen)[0]) as $row) {
		$file = 0;
		for ($i = 0; $i < strlen($row); $i++) {
			$ch = $row[$i];
			if (ctype_digit($ch))
				$file += intval($ch);
			else {
				$board[chr(97 + $file) . $rank] = $ch;
				$file++;
			}
		}
		$rank--;
	}
	return $board;
}

// does a move (UCI) on the board take a piece: onto an occupied square, or en passant
function move_captures($board, $uci)
{
	$from = substr($uci, 0, 2);
	$to = substr($uci, 2, 2);
	if (isset($board[$to]))
		return true;
	return isset($board[$from]) && strtolower($board[$from]) == "p" && $from[0] != $to[0];
}

// a move (UCI) played on the board (castling's rook and en passant included)
function play_move($board, $uci)
{
	$from = substr($uci, 0, 2);
	$to = substr($uci, 2, 2);
	if (!isset($board[$from]))
		return $board;
	$piece = $board[$from];
	if (strtolower($piece) == "p" && $from[0] != $to[0] && !isset($board[$to]))
		unset($board[$to[0] . $from[1]]);                          // en passant
	if (strtolower($piece) == "k" && abs(ord($from[0]) - ord($to[0])) == 2) {  // castling: the rook too
		$rank = $from[1];
		if ($to[0] == "g") { $board["f$rank"] = $board["h$rank"]; unset($board["h$rank"]); }
		else { $board["d$rank"] = $board["a$rank"]; unset($board["a$rank"]); }
	}
	unset($board[$from]);
	if (strlen($uci) > 4)
		$piece = ctype_upper($piece) ? strtoupper($uci[4]) : strtolower($uci[4]);
	$board[$to] = $piece;
	return $board;
}

// Hanging Pieces (a user's idea): a one-move puzzle (Lichess's oneMove) whose
// answer takes a piece, and isn't a mate: find the piece left free, and take it
function is_hanging_pieces($fen, $moves, $themes)
{
	if (!in_array("oneMove", $themes) || in_array("mate", $themes) || in_array("mateIn1", $themes))
		return false;
	$list = preg_split('/\s+/', trim($moves));
	if (count($list) != 2)
		return false;
	return move_captures(play_move(board_of_fen($fen), $list[0]), $list[1]);
}

// pieces in the position the player sees: the FEN's, less one if the
// opponent's first move captures (onto an occupied square, or en passant)
// does one of the player's moves (the 2nd, 4th, ...: the 1st is the opponent's)
// promote to a rook, bishop or knight?
function underpromotes($moves)
{
	$list = preg_split('/\s+/', trim($moves));
	for ($i = 1; $i < count($list); $i += 2)
		if (strlen($list[$i]) == 5 && $list[$i][4] != "q")
			return true;
	return false;
}

function pieces_after_first_move($fen, $moves)
{
	$parts = explode(" ", $fen);
	if (count($parts) < 2 || strlen($moves) < 4)
		return 0;
	$board = array();
	$rank = 8;
	foreach (explode("/", $parts[0]) as $row) {
		$file = 0;
		for ($i = 0; $i < strlen($row); $i++) {
			$ch = $row[$i];
			if (ctype_digit($ch))
				$file += intval($ch);
			else {
				$board[chr(97 + $file) . $rank] = $ch;
				$file++;
			}
		}
		$rank--;
	}
	$count = count($board);
	$from = substr($moves, 0, 2);
	$to = substr($moves, 2, 2);
	if (isset($board[$to]))
		$count--;
	else if (isset($board[$from]) && strtolower($board[$from]) == "p" && $from[0] != $to[0])
		$count--;                     // en passant
	return $count;
}

// list => <folder>/1.json, 2.json, ...; returns the number of files
function write_chunks($folder, $list, $chunk, &$bytes)
{
	if (!is_dir($folder))
		mkdir($folder, 0755, true);
	$n = 0;
	foreach (array_chunk($list, $chunk) as $part) {
		$n++;
		$text = '{"v":1,"puzzles":[' . "\n" . implode(",\n", $part) . "\n]}\n";
		file_put_contents("$folder/$n.json", $text);
		$bytes += strlen($text);
	}
	return $n;
}

function remove_tree($dir)
{
	foreach (array_diff(scandir($dir), array(".", "..")) as $item) {
		$path = "$dir/$item";
		is_dir($path) ? remove_tree($path) : unlink($path);
	}
	rmdir($dir);
}
