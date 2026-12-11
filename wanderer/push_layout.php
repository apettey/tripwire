<?php
// Fork-owned: where the Wanderer push (Tripwire -> Wanderer) puts the systems it adds, and when it moves the ones it added
// before. Pure (no database, no network; tests: wanderer/tests/wanderer_push_model_test.php). wanderer/push.php calls
// wanderer_push_layout() on the plan of wanderer_push_plan() (push_model.php).
//
// Wanderer's Map API (lib/wanderer_app/map/operations/systems.ex, POST /api/maps/<map>/systems): a system in "systems"
// takes position_x / position_y (integers, px, the top left of its box; both must be numbers, else Wanderer picks a spot
// itself); a system on the map already is moved there unless update_existing is false. GET /systems answers each system's
// position_x / position_y. Wanderer's boxes are 130 x 34 px (map_position_calculator.ex, SolarSystemNodeDefault.module.scss)
// and its own spacing is 180 x 75; its map snaps dragged boxes to 15 px (React Flow's default snap grid).
//
// The layout, by the mask's chain (Tripwire's connections the push keeps, and the wormhole connections that stay on the
// map, grouped into connected groups):
//   - the group with the mask's home system (Mask Admin > Discord's home when it is in the chain or on the map, else the
//     system marked Home in Wanderer; home also while it has no connection) is a
//     tree from home, left to right: each jump from home one column (WANDERER_LAYOUT_COL apart), each branch its own rows
//     (WANDERER_LAYOUT_ROW apart; a parent on the row of its first child), children in system id order;
//   - other groups the same from their own root, to the side: right of the home group, one under the other;
//   - nothing lands on a box already on the map: a spot taken is skipped (down the same column, then the next column).
// Placed once, a system stays where it is. A system added to a group with more than one system on the map goes next to
// the system it hangs from (the column right of it, first free row from that row down). A group is laid out again as a whole only
// when that changes meaningfully: a system the push added was never placed by the layout (added before it existed), or
// the group's systems were placed for another group (it joined home's chain, left it, two groups merged, home moved).
// Each system the push places keeps ['x', 'y', 'r' (the group it was placed for: home's id, or another group's)] in its
// mapping state (fork_wanderer_pushed). Only systems the push created and nobody marked are ever moved; one a Wanderer
// user moved (it isn't where the push put it; one added before the layout: not on Wanderer's own grid) is theirs from
// then on ('pin'), as are marked, locked and adopted ones. So
// a run that changes nothing moves nothing, and the push and Wanderer users never move the same system back and forth.

const WANDERER_LAYOUT_COL = 210;     // px between columns (Wanderer's box is 130 wide)
const WANDERER_LAYOUT_ROW = 75;      // px between rows (box 34 high, Wanderer's own spacing)
const WANDERER_LAYOUT_W = 130;       // Wanderer's box
const WANDERER_LAYOUT_H = 34;
const WANDERER_LAYOUT_GAP = 20;      // at least this much space between two boxes
const WANDERER_LAYOUT_SNAP = 15;     // Wanderer's snap grid: where a group starts

/** Whether a box at [x, y] keeps clear of every box in $taken ([[x, y], ...]) */
function wanderer_layout_free(array $taken, $x, $y) {
    foreach ($taken as [$tx, $ty]) {
        if (abs($tx - $x) < WANDERER_LAYOUT_W + WANDERER_LAYOUT_GAP && abs($ty - $y) < WANDERER_LAYOUT_H + WANDERER_LAYOUT_GAP) return false;
    }
    return true;
}

/** The first free spot from [x, y]: down the column, then the next columns */
function wanderer_layout_spot(array $taken, $x, $y) {
    for ($c = 0; $c < 12; $c++) {
        for ($k = 0; $k < 60; $k++) {
            $px = $x + $c * WANDERER_LAYOUT_COL;
            $py = $y + $k * WANDERER_LAYOUT_ROW;
            if (wanderer_layout_free($taken, $px, $py)) return [$px, $py];
        }
    }
    return [$x, $y];
}

function wanderer_layout_snap($v) {
    return (int) (ceil($v / WANDERER_LAYOUT_SNAP) * WANDERER_LAYOUT_SNAP);
}

/**
 * A tree of $members from $root (breadth-first over $adj, neighbours in id order): [parent => [children]], and each
 * member's place in it, [id => [column, row]] (column = jumps from the root; a leaf takes the next row, a parent the row
 * of its first child), and the BFS order.
 */
function wanderer_layout_tree(array $adj, array $members, $root) {
    $in = array_fill_keys($members, true);
    $children = [];
    $seen = [$root => true];
    $order = [$root];
    for ($i = 0; $i < count($order); $i++) {
        $n = $order[$i];
        foreach ($adj[$n] ?? [] as $m) {
            if (!isset($in[$m]) || isset($seen[$m])) continue;
            $seen[$m] = true;
            $children[$n][] = $m;
            $order[] = $m;
        }
    }
    $rel = [];
    $row = 0;
    $walk = function ($n, $depth) use (&$walk, &$rel, &$row, $children) {
        if (empty($children[$n])) { $rel[$n] = [$depth, $row++]; return; }
        foreach ($children[$n] as $c) $walk($c, $depth + 1);
        $rel[$n] = [$depth, $rel[$children[$n][0]][1]];
    };
    $walk($root, 0);
    return [$children, $rel, $order];
}

/**
 * Positions for the plan's new systems, and moves of systems the push placed before. $actions: wanderer_push_plan()'s;
 * $desired: wanderer_push_desired(); $mapping, $w: as wanderer_push_plan's ($w['pos'], $w['home']: wanderer_push_index);
 * $homeID: the mask's home system (0, or neither in the chain nor on the map: the system marked Home on the map, if it
 * is in the chain or on it); $opts:
 * wanderer_push_plan's ('protect': connections that stay on the map; 'gone'). A system the plan lets go of or removes
 * this run ('forget' / 'miss' / 'delete' sys) is left where it is, without a record.
 * Returns $actions with:
 *   - each 'create' of a system: 'pos' => [x, y], and its 'obj' state ['x', 'y', 'r'] (kept in the mapping);
 *   - 'move' sys actions (a system the push created, on the map: written as its new position): 'pos', 'state';
 *   - 'place' sys actions (only the mapping changes): 'state' (the layout's record of a system that stays where it is,
 *     or 'pin' => true: a Wanderer user moved it, it is never moved again).
 */
function wanderer_push_layout(array $actions, array $desired, array $mapping, array $w, $homeID = 0, array $opts = []) {
    // the groups: Tripwire's connections, and the wormhole connections on the map that stay (not ones the push removes
    // this run, as wanderer_push_drop_solo): what the map will show
    // An answer without positions (an older Wanderer?): nothing to lay out against; Wanderer places the new systems
    if (!empty($w['systems']) && empty($w['pos'])) return $actions;
    $adj = [];
    $edges = [];
    foreach ($desired['conns'] as $key => $c) {
        // (not one a Wanderer user deleted while Tripwire keeps the hole, nor one gone from the map: not drawn)
        if (!empty($mapping['conn:' . $key]['dismissed']) || isset($opts['gone']['conn:' . $key])) continue;
        $edges[] = [(int) $c['source'], (int) $c['target']];
    }
    foreach ($w['conns'] ?? [] as $key => $c) {
        $row = $mapping['conn:' . $key] ?? null;
        if ($row && empty($row['dismissed']) && !isset($desired['conns'][$key]) && !isset($opts['protect']['conn:' . $key])) continue;
        $edges[] = [(int) $c['source'], (int) $c['target']];
    }
    foreach ($edges as [$a, $b]) {
        if ($a === $b) continue;
        $adj[$a][$b] = $b;
        $adj[$b][$a] = $a;
    }
    foreach ($adj as &$ns) { $ns = array_values($ns); sort($ns); }
    unset($ns);
    $create = [];
    foreach ($actions as $i => $a) if ($a['op'] === 'create' && $a['kind'] === 'sys') $create[(int) $a['key']] = $i;
    // new systems that stand on signatures only (no connection: not in a group) start a group of their own
    foreach ($create as $id => $_) if (!isset($adj[$id])) $adj[$id] = [];
    if (!$adj) return $actions;
    // Home: the mask's, when it is in the chain or on the map; else the system marked Home on the map. Either stays home
    // while it has no connection (on the map; the push never removes the mask's home), so a group that left its chain is
    // still known as such
    $isHere = function ($id) use ($adj, $w) { return $id && (isset($adj[$id]) || isset($w['systems'][$id])); };
    $home = (int) $homeID;
    if (!$isHere($home)) $home = $isHere((int) ($w['home'] ?? 0)) ? (int) $w['home'] : $home;
    // systems the plan lets go of or removes this run: not the push's to place any more
    $letGo = [];
    foreach ($actions as $a) if ($a['kind'] === 'sys' && in_array($a['op'], ['forget', 'miss', 'delete', 'unlock'], true)) $letGo[(int) $a['key']] = true;

    // What each system is: 'fixed' (on the map, stays), 'move' (the push's, may be moved), 'new' (added now), 'ghost'
    // (neither: not on the map, not added now)
    $class = [];
    $state = [];
    $out = [];
    foreach (array_keys($adj) as $id) {
        $pos = $w['pos'][$id] ?? null;
        $row = $mapping['sys:' . $id] ?? null;
        $st = is_array($row['state'] ?? null) ? $row['state'] : [];
        $state[$id] = $st;
        if (isset($w['systems'][$id]) && $pos) {
            $ours = $row && ($row['origin'] ?? '') === 'created' && empty($w['systems'][$id]['marked']) && empty($st['pin']) && !isset($letGo[$id]);
            // not where the push put it: a Wanderer user moved it, theirs from now on (wanderer_push_dragged)
            if ($ours && wanderer_push_dragged($st, $pos)) {
                $out[] = ['op' => 'place', 'kind' => 'sys', 'key' => (string) $id, 'row' => $row, 'state' => $st + ['pin' => true]];
                $ours = false;
            }
            $class[$id] = $ours ? 'move' : 'fixed';
        } else {
            $class[$id] = isset($create[$id]) ? 'new' : 'ghost';
        }
    }

    // Groups: home's first, then the bigger ones, then by their lowest system id
    $group = [];
    $groups = [];
    foreach (array_keys($adj) as $id) {
        if (isset($group[$id])) continue;
        $g = count($groups);
        $list = [$id];
        $group[$id] = $g;
        for ($i = 0; $i < count($list); $i++) foreach ($adj[$list[$i]] as $m) if (!isset($group[$m])) { $group[$m] = $g; $list[] = $m; }
        sort($list);
        $groups[] = $list;
    }
    usort($groups, function ($x, $y) use ($home) {
        $hx = $home && in_array($home, $x, true);
        $hy = $home && in_array($home, $y, true);
        if ($hx !== $hy) return $hx ? -1 : 1;
        return count($y) - count($x) ?: $x[0] - $y[0];
    });

    // Which groups are laid out again, and the group label each system is placed under
    $plans = [];
    foreach ($groups as $members) {
        $isHome = $home && in_array($home, $members, true);
        $movers = array_values(array_filter($members, function ($id) use ($class) { return $class[$id] === 'move'; }));
        $legacy = false;
        $recorded = [];
        foreach ($movers as $id) {
            if (!isset($state[$id]['x'], $state[$id]['y'], $state[$id]['r'])) $legacy = true;
            else $recorded[(int) $state[$id]['r']] = true;
        }
        if ($isHome) {
            $label = $home;
            $again = $legacy || array_diff(array_keys($recorded), [$home]);
        } else {
            $cand = array_diff(array_keys($recorded), [$home]);
            $label = $cand ? min($cand) : $members[0];
            $again = $legacy || count($recorded) > 1 || ($home && isset($recorded[$home]));
        }
        $plans[] = ['members' => $members, 'home' => $isHome, 'label' => $label, 'again' => (bool) $again];
    }

    // What is on the map and stays where it is
    $taken = [];
    $moving = [];
    foreach ($plans as $p) if ($p['again']) foreach ($p['members'] as $id) if ($class[$id] === 'move') $moving[$id] = true;
    foreach ($w['pos'] as $id => $pos) if (!isset($moving[$id])) $taken[] = $pos;

    $placed = [];      // id => [x, y] decided this run (new and moved)
    $where = function ($id) use (&$placed, $w) { return $placed[$id] ?? ($w['pos'][$id] ?? null); };
    $homeRight = null;
    $homeTop = null;
    $lane = null;      // [x, y]: where the next other group goes
    foreach ($plans as $idx => $p) {
        $members = $p['members'];
        $root = $p['home'] ? $home : null;
        $staying = [];
        foreach ($members as $id) {
            if (($class[$id] === 'fixed' || ($class[$id] === 'move' && !$p['again'])) && isset($w['pos'][$id])) $staying[] = $id;
        }
        if ($root === null) $root = $staying ? min(array_filter($staying, function ($id) use ($class) { return $class[$id] === 'fixed'; }) ?: $staying) : $members[0];
        [$children, $rel, $order] = wanderer_layout_tree($adj, $members, $root);
        $todo = array_values(array_filter($order, function ($id) use ($class, $staying) { return !in_array($id, $staying, true) && $class[$id] !== 'ghost'; }));
        if (!$todo) {
            if ($p['home']) foreach ($members as $id) if (($xy = $where($id)) !== null) { $homeRight = max($homeRight ?? $xy[0], $xy[0]); $homeTop = min($homeTop ?? $xy[1], $xy[1]); }
            continue;
        }

        if (!$staying) {
            // the whole group is placed now, as one block in free space
            $maxCol = max(array_column($rel, 0));
            $maxRow = max(array_column($rel, 1));
            // home's group (or, without a home, the first group) where the map starts, else right of what is there
            if ($p['home'] || (!$home && $idx === 0)) {
                $start = [0, 0];
                $fits = function ($ox, $oy) use ($rel, $taken) {
                    foreach ($rel as [$c, $r]) if (!wanderer_layout_free($taken, $ox + $c * WANDERER_LAYOUT_COL, $oy + $r * WANDERER_LAYOUT_ROW)) return false;
                    return true;
                };
                if (!$fits(0, 0)) {
                    $start = [wanderer_layout_snap(max(array_column($taken, 0)) + WANDERER_LAYOUT_COL), wanderer_layout_snap(min(array_column($taken, 1)))];
                }
            } else {
                if ($lane === null) {
                    $ys = array_column($taken, 1);
                    $right = $homeRight ?? ($taken ? max(array_column($taken, 0)) : -WANDERER_LAYOUT_COL * 2 + WANDERER_LAYOUT_W);
                    $lane = [wanderer_layout_snap($right + WANDERER_LAYOUT_COL * 2), wanderer_layout_snap($homeTop ?? ($ys ? min($ys) : 0))];
                }
                $start = null;
                for ($k = 0; $k < 400 && $start === null; $k++) {
                    $oy = $lane[1] + $k * WANDERER_LAYOUT_ROW;
                    $ok = true;
                    foreach ($rel as [$c, $r]) if (!wanderer_layout_free($taken, $lane[0] + $c * WANDERER_LAYOUT_COL, $oy + $r * WANDERER_LAYOUT_ROW)) { $ok = false; break; }
                    if ($ok) $start = [$lane[0], $oy];
                }
                if ($start === null) $start = [wanderer_layout_snap(max(array_column($taken, 0)) + WANDERER_LAYOUT_COL * 2), $lane[1]];
                $lane[1] = $start[1] + ($maxRow + 2) * WANDERER_LAYOUT_ROW;
            }
            foreach ($order as $id) {
                $xy = wanderer_layout_spot($taken, $start[0] + $rel[$id][0] * WANDERER_LAYOUT_COL, $start[1] + $rel[$id][1] * WANDERER_LAYOUT_ROW);
                $placed[$id] = $xy;
                if ($class[$id] !== 'ghost') $taken[] = $xy;
            }
        } elseif ($p['again'] || count($staying) === 1) {
            // laid out again, or only one system of it is on the map (home, say): a tree around what stays, its place set
            // by the root (or the first system that stays)
            // Row by row: a box that has to go further down (its spot is taken) takes the rows below it down with it, so
            // the branches under it stay level
            $anchor = in_array($root, $staying, true) ? $root : array_values(array_intersect($order, $staying))[0];
            $off = [$w['pos'][$anchor][0] - $rel[$anchor][0] * WANDERER_LAYOUT_COL, $w['pos'][$anchor][1] - $rel[$anchor][1] * WANDERER_LAYOUT_ROW];
            $rows = array_values(array_filter($order, function ($id) use ($staying) { return !in_array($id, $staying, true); }));
            usort($rows, function ($x, $y) use ($rel) { return $rel[$x][1] - $rel[$y][1] ?: $rel[$x][0] - $rel[$y][0]; });
            $shift = 0;
            foreach ($rows as $id) {
                $x = $off[0] + $rel[$id][0] * WANDERER_LAYOUT_COL;
                $y = $off[1] + ($rel[$id][1] + $shift) * WANDERER_LAYOUT_ROW;
                for ($k = 0; $k < 60 && !wanderer_layout_free($taken, $x, $y + $k * WANDERER_LAYOUT_ROW); $k++);
                $xy = $k < 60 ? [$x, $y + $k * WANDERER_LAYOUT_ROW] : wanderer_layout_spot($taken, $x + WANDERER_LAYOUT_COL, $y);
                $shift += $k < 60 ? $k : 0;
                $placed[$id] = $xy;
                if ($class[$id] !== 'ghost') $taken[] = $xy;
            }
        } else {
            // added to a group on the map: next to the system it hangs from (breadth-first from what is there)
            $queue = array_values(array_intersect($order, $staying));
            $seen = array_fill_keys($queue, true);
            for ($i = 0; $i < count($queue); $i++) {
                $n = $queue[$i];
                foreach ($adj[$n] as $m) {
                    if (isset($seen[$m])) continue;
                    $seen[$m] = true;
                    $queue[] = $m;
                    $from = $where($n);
                    $xy = $from ? wanderer_layout_spot($taken, $from[0] + WANDERER_LAYOUT_COL, $from[1]) : wanderer_layout_spot($taken, 0, 0);
                    $placed[$m] = $xy;
                    if ($class[$m] !== 'ghost') $taken[] = $xy;
                }
            }
        }
        if ($p['home']) foreach ($members as $id) if ($class[$id] !== 'ghost' && ($xy = $where($id)) !== null) { $homeRight = max($homeRight ?? $xy[0], $xy[0]); $homeTop = min($homeTop ?? $xy[1], $xy[1]); }

        // What to write: new systems at their spot, the push's systems moved (or only recorded where they are)
        foreach ($members as $id) {
            if (!isset($placed[$id]) || $class[$id] === 'ghost') continue;
            $rec = ['x' => $placed[$id][0], 'y' => $placed[$id][1], 'r' => $p['label']];
            if ($class[$id] === 'new') {
                $actions[$create[$id]]['pos'] = $placed[$id];
                $actions[$create[$id]]['obj']['state'] = $rec;
            } elseif ($class[$id] === 'move') {
                $row = $mapping['sys:' . $id];
                $op = $placed[$id] === $w['pos'][$id] ? 'place' : 'move';
                // (the record of the root a link for the chain around one system added and locked stays, wanderer/scope.php)
                $keep = array_intersect_key(is_array($row['state'] ?? null) ? $row['state'] : [], ['added' => 1, 'locked' => 1]);
                $out[] = ['op' => $op, 'kind' => 'sys', 'key' => (string) $id, 'row' => $row, 'pos' => $placed[$id], 'state' => $rec + $keep];
            }
        }
    }
    return array_merge($actions, $out);
}
