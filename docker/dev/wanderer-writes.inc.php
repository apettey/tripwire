<?php
// Dev / tests only: the writes of Wanderer's Map API as the push (wanderer/push.php) uses them, on the fake map's state
// (docker/dev/wanderer-mock.php keeps it in a file; wanderer/tests/wanderer_push_sync_test.php in memory). Same shapes and
// rules as Wanderer (lib/wanderer_app/map/operations/{systems,connections,signatures}.ex):
//   POST   systems                {systems: [{solar_system_id, position_x, position_y, update_existing}], connections: [...]}:
//                                 systems put on the map at position_x / position_y, or where Wanderer's own
//                                 PositionCalculator would put them when not given (the first free spot of a spiral around
//                                 0,0); a system on the map already is moved there unless update_existing is false
//                                 (Systems.create_system_batch); a connection is found by its two systems either way round
//                                 and updated (mass_status, time_status, ship_size_type, type, locked; wormhole_type only
//                                 when created), else created (its systems added like a system without a position)
//   POST   signatures             upsert by eve_id in the system (the system goes on the map); answers {data: signature}.
//                                 Like Wanderer's (SignaturesImpl.parse_signatures), the upsert sets name, description,
//                                 temporary_name, type and custom_info to what was sent, empty when left out;
//                                 linked_system_id only when sent
//   PUT    signatures/<id>        the fields given over the stored ones, but temporary_name only when given (Wanderer's
//                                 update_signature doesn't carry it over)
//   PUT    systems/<solar system id>  the fields given (temporary_name, custom_name, description, tag, status, labels,
//                                 locked, position_x / _y: MapSystemAPIController.update, APIUtils.extract_update_params; a
//                                 null is left out); an empty temporary_name clears it (Ash stores "" as nil); 404 when the
//                                 system isn't on the map; announces system_metadata_changed
//   DELETE signatures/<id>        also removes the signature its linked system has back to this one (a hole's other
//                                 side), as Wanderer does; an id that isn't there answers 422 (Wanderer: unexpected_error)
//   DELETE signatures/<id>, connections/<id>, connections?solar_system_source=&solar_system_target=, systems/<solar system id>
// Returns [HTTP status, answer]; $now: ISO time; $event: fn($type, $payload) (the mock announces changes on its stream).

function wm_write_iso() { return gmdate('Y-m-d\TH:i:s') . '.000000Z'; }

/**
 * Where Wanderer puts a system added without a position (lib/wanderer_app/map/map_position_calculator.ex,
 * get_new_system_position(nil, ...)): the first spot, ring by ring around 0,0 (180 x 75 px steps, each ring in its
 * left_to_right order), whose 130 x 34 box touches no visible system's box.
 */
function wm_write_auto_position(array $s) {
    $boxes = [];
    foreach ($s['systems'] as $sys) if ($sys['visible']) $boxes[] = [(int) ($sys['position_x'] ?? 0), (int) ($sys['position_y'] ?? 0)];
    for ($level = 1; $level < 100; $level++) {
        $n = 1 + $level * 2;
        $min = -intdiv($n, 2);
        $max = intdiv($n, 2);
        $edge = [];
        for ($y = $min; $y <= $max; $y++) $edge[] = [$max, $y];
        for ($x = $max; $x >= $min; $x--) $edge[] = [$x, $max];
        for ($y = $max; $y >= $min; $y--) $edge[] = [$min, $y];
        for ($x = $min; $x <= $max; $x++) $edge[] = [$x, $min];
        $edge = array_values(array_unique(array_map('json_encode', $edge)));
        $start = intdiv($n, 2);
        $edge = array_merge(array_slice($edge, $start), array_slice($edge, 0, $start));
        foreach ($edge as $e) {
            [$x, $y] = json_decode($e, true);
            $x *= 180;
            $y *= 75;
            $free = true;
            foreach ($boxes as [$bx, $by]) if ($x <= $bx + 130 && $bx <= $x + 130 && $y <= $by + 34 && $by <= $y + 34) { $free = false; break; }
            if ($free) return [$x, $y];
        }
    }
    return [0, 0];
}

/** Puts a system on the map ($pos: [x, y] or null: Wanderer's own choice); one there already moves to $pos when $move */
function wm_write_put_system(array &$s, $id, callable $event, ?array $pos = null, $move = false) {
    $id = (int) $id;
    foreach ($s['systems'] as &$sys) if ((int) $sys['solar_system_id'] === $id) {
        if (!$sys['visible']) {
            [$sys['position_x'], $sys['position_y']] = $pos ?? wm_write_auto_position($s);
            $sys['visible'] = true;
            // (as Wanderer's cleanup_temporary_name! etc. when a system comes back: map_server_systems_impl.ex)
            foreach (['temporary_name', 'tag', 'labels', 'linked_sig_eve_id'] as $k) if (array_key_exists($k, $sys)) $sys[$k] = null;
            $event('add_system', ['solar_system_id' => $id]);
        } elseif ($pos !== null && $move) {
            [$sys['position_x'], $sys['position_y']] = $pos;
            $sys['updated_at'] = wm_write_iso();
            $event('system_metadata_changed', ['solar_system_id' => $id]);
        }
        return;
    }
    unset($sys);
    [$x, $y] = $pos ?? wm_write_auto_position($s);
    $s['systems'][] = ['id' => sprintf('0b6b4c4e-1a01-4c55-8a10-%012d', 500 + count($s['systems'])), 'map_id' => $s['map']['id'] ?? '', 'solar_system_id' => $id,
        'original_name' => 'J' . substr((string) $id, -6), 'name' => 'J' . substr((string) $id, -6), 'custom_name' => null, 'temporary_name' => null, 'description' => null,
        'tag' => null, 'labels' => null, 'locked' => false, 'visible' => true, 'status' => 0, 'position_x' => $x, 'position_y' => $y,
        'inserted_at' => wm_write_iso(), 'updated_at' => wm_write_iso()];
    $event('add_system', ['solar_system_id' => $id]);
}

function wm_write(array &$s, $method, $sub, array $query, ?array $body, ?callable $event = null) {
    $event = $event ?: function () {};
    $now = wm_write_iso();
    $body = $body ?: [];
    if ($method === 'POST' && $sub === 'systems') {
        $made = ['systems' => 0, 'connections' => ['created' => 0, 'updated' => 0]];
        foreach ($body['systems'] ?? [] as $sys) {
            // (Wanderer: position_x and position_y both numbers, else its own choice; update_existing defaults to true)
            $pos = isset($sys['position_x'], $sys['position_y']) && is_numeric($sys['position_x']) && is_numeric($sys['position_y'])
                ? [(int) round($sys['position_x']), (int) round($sys['position_y'])] : null;
            wm_write_put_system($s, $sys['solar_system_id'], $event, $pos, !array_key_exists('update_existing', $sys) || $sys['update_existing'] !== false);
            $made['systems']++;
        }
        foreach ($body['connections'] ?? [] as $c) {
            $a = (int) ($c['solar_system_source'] ?? 0);
            $b = (int) ($c['solar_system_target'] ?? 0);
            $found = false;
            foreach ($s['connections'] as &$e) {
                if (!(($e['solar_system_source'] === $a && $e['solar_system_target'] === $b) || ($e['solar_system_source'] === $b && $e['solar_system_target'] === $a))) continue;
                foreach (['mass_status', 'time_status', 'ship_size_type', 'type', 'locked'] as $k) if (array_key_exists($k, $c)) $e[$k] = $c[$k];
                $e['updated_at'] = $now;
                $found = true;
                $made['connections']['updated']++;
                $event('connection_updated', ['connection_id' => $e['id'], 'solar_system_source' => $e['solar_system_source'], 'solar_system_target' => $e['solar_system_target']]);
                break;
            }
            unset($e);
            if ($found) continue;
            wm_write_put_system($s, $a, $event);
            wm_write_put_system($s, $b, $event);
            // (an id never given before: removed connections leave the list, so its length can repeat one)
            $s['made'] = (int) ($s['made'] ?? 0) + 1;
            $id = sprintf('c0000000-0000-4000-8000-%012d', 900 + $s['made']);
            while (in_array($id, array_column($s['connections'], 'id'), true)) { $s['made']++; $id = sprintf('c0000000-0000-4000-8000-%012d', 900 + $s['made']); }
            $s['connections'][] = ['id' => $id, 'map_id' => $s['map']['id'] ?? '', 'solar_system_source' => $a, 'solar_system_target' => $b,
                'mass_status' => (int) ($c['mass_status'] ?? 0), 'time_status' => (int) ($c['time_status'] ?? 0), 'ship_size_type' => (int) ($c['ship_size_type'] ?? 2),
                'type' => (int) ($c['type'] ?? 0), 'wormhole_type' => $c['wormhole_type'] ?? null, 'locked' => false, 'inserted_at' => $now, 'updated_at' => $now];
            $made['connections']['created']++;
            $event('connection_added', ['connection_id' => $id, 'solar_system_source' => $a, 'solar_system_target' => $b]);
        }
        return [200, ['data' => $made]];
    }
    if ($method === 'POST' && $sub === 'signatures') {
        $sys = (int) ($body['solar_system_id'] ?? 0);
        $eve = strtoupper((string) ($body['eve_id'] ?? ''));
        if ($sys < 30000000 || $eve === '') return [422, ['error' => 'missing_params']];
        wm_write_put_system($s, $sys, $event);
        $fields = array_diff_key($body, ['solar_system_id' => 1, 'id' => 1]);
        foreach ($s['signatures'] as &$sig) {
            if ($sig['deleted'] || (int) $sig['solar_system_id'] !== $sys || $sig['eve_id'] !== $eve) continue;
            foreach (['name', 'description', 'temporary_name', 'type', 'custom_info'] as $k) if (!array_key_exists($k, $fields)) $fields[$k] = null;
            $sig = array_merge($sig, $fields, ['updated_at' => $now]);
            $event('signatures_updated', ['solar_system_id' => $sys]);
            return [201, ['data' => $sig]];
        }
        unset($sig);
        $sig = array_merge(['id' => sprintf('51000000-0000-4000-8000-%012d', 500 + count($s['signatures'])), 'solar_system_id' => $sys, 'eve_id' => $eve,
            'character_eve_id' => '2112625428', 'name' => '', 'description' => null, 'temporary_name' => null, 'type' => null, 'linked_system_id' => null,
            'kind' => 'Cosmic Signature', 'group' => '', 'custom_info' => null, 'deleted' => false, 'inserted_at' => $now, 'updated_at' => $now, 'update_forced_at' => null], $fields);
        $s['signatures'][] = $sig;
        $event('signature_added', ['solar_system_id' => $sys, 'eve_id' => $eve]);
        return [201, ['data' => $sig]];
    }
    if (preg_match('~^signatures/([A-Za-z0-9-]+)$~', $sub, $m)) {
        foreach ($s['signatures'] as &$sig) {
            if ($sig['id'] !== $m[1] || $sig['deleted']) continue;
            if ($method === 'PUT') {
                $sig = array_merge($sig, ['temporary_name' => null], array_diff_key($body, ['id' => 1, 'solar_system_id' => 1, 'eve_id' => 1]), ['updated_at' => $now]);
                $event('signatures_updated', ['solar_system_id' => $sig['solar_system_id']]);
                return [200, ['data' => $sig]];
            }
            if ($method === 'DELETE') {
                $sig['deleted'] = true;
                $sig['updated_at'] = $now;
                $event('signature_removed', ['solar_system_id' => $sig['solar_system_id'], 'eve_id' => $sig['eve_id']]);
                $from = (int) $sig['solar_system_id'];
                $to = (int) ($sig['linked_system_id'] ?? 0);
                unset($sig);
                if ($to) $s['signatures'] = array_values(array_filter($s['signatures'], function ($o) use ($from, $to) {
                    return $o['deleted'] || (int) $o['solar_system_id'] !== $to || (int) ($o['linked_system_id'] ?? 0) !== $from;
                }));
                return [204, null];
            }
        }
        return $method === 'DELETE' ? [422, ['error' => 'unexpected_error']] : [404, ['error' => 'not_found']];
    }
    if ($method === 'DELETE' && preg_match('~^connections(?:/([A-Za-z0-9-]+))?$~', $sub, $m)) {
        foreach ($s['connections'] as $i => $c) {
            $hit = isset($m[1]) ? $c['id'] === $m[1]
                : in_array([(int) ($query['solar_system_source'] ?? 0), (int) ($query['solar_system_target'] ?? 0)], [[$c['solar_system_source'], $c['solar_system_target']], [$c['solar_system_target'], $c['solar_system_source']]], true);
            if (!$hit) continue;
            array_splice($s['connections'], $i, 1);
            $event('connection_removed', ['connection_id' => $c['id'], 'solar_system_source' => $c['solar_system_source'], 'solar_system_target' => $c['solar_system_target']]);
            return [204, null];
        }
        return [404, ['error' => 'not_found']];
    }
    if ($method === 'PUT' && preg_match('~^systems/(\d+)$~', $sub, $m)) {
        foreach ($s['systems'] as &$sys) {
            if ((int) $sys['solar_system_id'] !== (int) $m[1] || !$sys['visible']) continue;
            foreach (['temporary_name', 'custom_name', 'description', 'tag', 'status', 'labels', 'locked', 'position_x', 'position_y'] as $k) {
                if (!array_key_exists($k, $body) || $body[$k] === null) continue;
                $sys[$k] = is_string($body[$k]) && trim($body[$k]) === '' ? null : $body[$k];
            }
            $sys['updated_at'] = $now;
            $event('system_metadata_changed', ['solar_system_id' => (int) $m[1]]);
            return [200, ['data' => $sys]];
        }
        return [404, ['error' => 'not_found']];
    }
    if ($method === 'DELETE' && preg_match('~^systems/(\d+)$~', $sub, $m)) {
        foreach ($s['systems'] as &$sys) {
            if ((int) $sys['solar_system_id'] !== (int) $m[1] || !$sys['visible']) continue;
            $sys['visible'] = false;
            $s['connections'] = array_values(array_filter($s['connections'], function ($c) use ($m) { return $c['solar_system_source'] !== (int) $m[1] && $c['solar_system_target'] !== (int) $m[1]; }));
            $event('deleted_system', ['solar_system_id' => (int) $m[1]]);
            return [200, ['data' => ['deleted' => true]]];
        }
        return [404, ['data' => ['deleted' => false, 'error' => 'System not found']]];
    }
    return [404, ['error' => 'Not found']];
}
