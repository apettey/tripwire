<?php
// Dev / tests only: the writes of Wanderer's Map API as the push (wanderer/push.php) uses them, on the fake map's state
// (docker/dev/wanderer-mock.php keeps it in a file; wanderer/tests/wanderer_push_sync_test.php in memory). Same shapes and
// rules as Wanderer (lib/wanderer_app/map/operations/{systems,connections,signatures}.ex):
//   POST   systems                {systems: [{solar_system_id}], connections: [...]}: systems put on the map; a connection is
//                                 found by its two systems either way round and updated (mass_status, time_status,
//                                 ship_size_type, type, locked; wormhole_type only when created), else created
//   POST   signatures             upsert by eve_id in the system (the system goes on the map); answers {data: signature}.
//                                 Like Wanderer's (SignaturesImpl.parse_signatures), the upsert sets name, description,
//                                 temporary_name, type and custom_info to what was sent, empty when left out;
//                                 linked_system_id only when sent
//   PUT    signatures/<id>        the fields given over the stored ones, but temporary_name only when given (Wanderer's
//                                 update_signature doesn't carry it over)
//   DELETE signatures/<id>        also removes the signature its linked system has back to this one (a hole's other
//                                 side), as Wanderer does; an id that isn't there answers 422 (Wanderer: unexpected_error)
//   DELETE signatures/<id>, connections/<id>, connections?solar_system_source=&solar_system_target=, systems/<solar system id>
// Returns [HTTP status, answer]; $now: ISO time; $event: fn($type, $payload) (the mock announces changes on its stream).

function wm_write_iso() { return gmdate('Y-m-d\TH:i:s') . '.000000Z'; }

function wm_write_put_system(array &$s, $id, callable $event) {
    $id = (int) $id;
    foreach ($s['systems'] as &$sys) if ((int) $sys['solar_system_id'] === $id) {
        if (!$sys['visible']) { $sys['visible'] = true; $event('add_system', ['solar_system_id' => $id]); }
        return;
    }
    unset($sys);
    $s['systems'][] = ['id' => sprintf('0b6b4c4e-1a01-4c55-8a10-%012d', 500 + count($s['systems'])), 'map_id' => $s['map']['id'] ?? '', 'solar_system_id' => $id,
        'original_name' => 'J' . substr((string) $id, -6), 'name' => 'J' . substr((string) $id, -6), 'custom_name' => null, 'temporary_name' => null, 'description' => null,
        'tag' => null, 'labels' => null, 'locked' => false, 'visible' => true, 'status' => 0, 'position_x' => 0, 'position_y' => 0,
        'inserted_at' => wm_write_iso(), 'updated_at' => wm_write_iso()];
    $event('add_system', ['solar_system_id' => $id]);
}

function wm_write(array &$s, $method, $sub, array $query, ?array $body, ?callable $event = null) {
    $event = $event ?: function () {};
    $now = wm_write_iso();
    $body = $body ?: [];
    if ($method === 'POST' && $sub === 'systems') {
        $made = ['systems' => 0, 'connections' => ['created' => 0, 'updated' => 0]];
        foreach ($body['systems'] ?? [] as $sys) { wm_write_put_system($s, $sys['solar_system_id'], $event); $made['systems']++; }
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
