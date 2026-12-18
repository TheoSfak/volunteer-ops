<?php
/**
 * VolunteerOps - Drone registry (Action Room live video, v3.544.0)
 *
 * A drone's row never changes its LiveKit room: see livekitDroneRoomName()
 * and the design doc's §2 accepted trade-off. createDrone() is the only
 * place that calls livekitCreateIngress() — it is a one-time provisioning
 * step, not something any live-video request path touches.
 */

if (!defined('VOLUNTEEROPS')) {
    die('Direct access not permitted');
}

/** Every drone, active or not — for the settings.php management list. */
function allDrones(): array {
    return dbFetchAll("SELECT id, name, model, is_active, livekit_rtmp_url, livekit_stream_key, created_at FROM drones ORDER BY name");
}

/** Drones the request-video picker and the Action Room's poll may surface. */
function activeDrones(): array {
    return dbFetchAll("SELECT id, name, model FROM drones WHERE is_active = 1 ORDER BY name");
}

function deactivateDrone(int $id): void {
    dbExecute("UPDATE drones SET is_active = 0 WHERE id = ?", [$id]);
}

function reactivateDrone(int $id): void {
    dbExecute("UPDATE drones SET is_active = 1 WHERE id = ?", [$id]);
}

/**
 * The generic "ingress failed" flash with the technical detail appended,
 * for a createDrone()/rotateDroneKey() failure. Safe to show in full: this
 * whole flow is system-admin-only (settings.php), and otherwise the detail
 * is visible only in the server's error_log, which an admin reporting a
 * production failure has no easy way to reach.
 */
function droneIngressErrorMessage(): string {
    $detail = livekitLastErrorDetail();
    return $detail !== '' ? t('drone.ingress_failed') . ' (' . $detail . ')' : t('drone.ingress_failed');
}

/**
 * Deletes every Ingress object LiveKit has that no local drone row
 * references — see the system-admin "Καθαρισμός ορφανών Ingress" action in
 * settings.php. These accumulate when createDrone()/rotateDroneKey() fails
 * after CreateIngress already succeeded on LiveKit's side (droneIngressErrorMessage()
 * surfaces exactly that failure), and each one permanently occupies a slot
 * against the project's concurrent-Ingress quota until deleted.
 *
 * @return array{ok:bool, deleted:int, error?:string}
 */
function cleanupOrphanedIngress(): array {
    $remote = livekitListIngress();
    if ($remote === null) {
        return ['ok' => false, 'deleted' => 0, 'error' => droneIngressErrorMessage()];
    }
    $knownRows = dbFetchAll("SELECT livekit_ingress_id FROM drones WHERE livekit_ingress_id IS NOT NULL");
    $knownIds = array_flip(array_column($knownRows, 'livekit_ingress_id'));

    $deleted = 0;
    foreach ($remote as $ingress) {
        if (isset($knownIds[$ingress['ingressId']])) {
            continue;
        }
        if (livekitDeleteIngress($ingress['ingressId'])) {
            $deleted++;
        }
    }
    return ['ok' => true, 'deleted' => $deleted];
}

/**
 * Provisions a brand-new drone: inserts the row, then calls LiveKit once to
 * create its permanent Ingress and stores the returned URL/key. If the
 * Ingress call fails, the drone row is deleted again rather than left with
 * no RTMP destination — a drone with nothing to give the pilot is worse than
 * no drone at all, because it would show up as a request option that can
 * never go live.
 *
 * @return array{ok:bool,error?:string,id?:int}
 */
function createDrone(string $name, ?string $model, int $createdBy): array {
    $name = trim($name);
    if ($name === '') {
        return ['ok' => false, 'error' => t('drone.name_required')];
    }
    if (!livekitConfigured()) {
        return ['ok' => false, 'error' => t('live.not_configured')];
    }

    $id = (int) dbInsert(
        "INSERT INTO drones (name, model, is_active, created_by, created_at) VALUES (?, ?, 1, ?, NOW())",
        [$name, $model !== null ? trim($model) : null, $createdBy]
    );

    $ingress = livekitCreateIngress(livekitDroneRoomName($id), 'drone' . $id, $name);
    if ($ingress === null) {
        dbExecute("DELETE FROM drones WHERE id = ?", [$id]);
        return ['ok' => false, 'error' => droneIngressErrorMessage()];
    }

    dbExecute(
        "UPDATE drones SET livekit_ingress_id = ?, livekit_rtmp_url = ?, livekit_stream_key = ? WHERE id = ?",
        [$ingress['ingressId'], $ingress['url'], $ingress['streamKey'], $id]
    );
    logAudit('create_drone', 'drones', $id, null, ['name' => $name, 'model' => $model]);
    return ['ok' => true, 'id' => $id];
}

/**
 * "Νέο κλειδί": deletes the old Ingress (if any — a half-provisioned drone
 * from a prior failed createDrone() may have none) and provisions a fresh
 * one. Only ever called by an explicit admin action, never automatically.
 *
 * @return array{ok:bool,error?:string}
 */
function rotateDroneKey(int $id): array {
    $drone = dbFetchOne("SELECT id, name, livekit_ingress_id FROM drones WHERE id = ?", [$id]);
    if (!$drone) {
        return ['ok' => false, 'error' => t('drone.not_found')];
    }
    if (!empty($drone['livekit_ingress_id'])) {
        livekitDeleteIngress($drone['livekit_ingress_id']);
    }
    $ingress = livekitCreateIngress(livekitDroneRoomName($id), 'drone' . $id, $drone['name']);
    if ($ingress === null) {
        return ['ok' => false, 'error' => droneIngressErrorMessage()];
    }
    dbExecute(
        "UPDATE drones SET livekit_ingress_id = ?, livekit_rtmp_url = ?, livekit_stream_key = ? WHERE id = ?",
        [$ingress['ingressId'], $ingress['url'], $ingress['streamKey'], $id]
    );
    logAudit('rotate_drone_key', 'drones', $id);
    return ['ok' => true];
}
