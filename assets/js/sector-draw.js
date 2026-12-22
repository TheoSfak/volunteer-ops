/*
 * Geometry for drawing sectors and hasty-search lines by hand (SAR phase 4). Pure functions.
 */
const drawUtils = typeof module !== 'undefined' && module.exports
    ? require('./war-room-utils.js')
    : {metersPerDegreeLat, metersPerDegreeLng};

// Metres east/north of (lat, lng).
function sectorDrawPlane(lat, lng) {
    const kx = drawUtils.metersPerDegreeLng(lat), ky = drawUtils.metersPerDegreeLat(lat);
    return {
        xy: p => [(p[1] - lng) * kx, (p[0] - lat) * ky],
        at: (x, y) => ({lat: lat + y / ky, lng: lng + x / kx}),
    };
}

// The point of segment a-b nearest the origin: [x, y, distance, fraction along the segment].
function sectorDrawNearest([ax, ay], [bx, by]) {
    const dx = bx - ax, dy = by - ay, l2 = dx * dx + dy * dy;
    const u = l2 ? Math.max(0, Math.min(1, -(ax * dx + ay * dy) / l2)) : 0;
    const x = ax + u * dx, y = ay + u * dy;
    return [x, y, Math.hypot(x, y), u];
}

// Corners first: two sectors that share one leave no gap between them. Then the nearest line.
function sectorSnap(lat, lng, targets, maxM) {
    const plane = sectorDrawPlane(lat, lng);
    let best = null;
    (targets.points || []).forEach(p => {
        const d = Math.hypot(...plane.xy(p));
        if (d <= maxM && (!best || d < best.d)) best = {d, lat: p[0], lng: p[1], kind: 'vertex'};
    });
    if (!best) {
        (targets.lines || []).forEach(line => {
            for (let i = 1; i < line.length; i++) {
                const [x, y, d] = sectorDrawNearest(plane.xy(line[i - 1]), plane.xy(line[i]));
                if (d <= maxM && (!best || d < best.d)) best = {d, ...plane.at(x, y), kind: 'line'};
            }
        });
    }
    return best ? {lat: best.lat, lng: best.lng, kind: best.kind} : {lat, lng, kind: null};
}

function sectorPathLength(path) {
    let sum = 0;
    for (let i = 1; i < path.length; i++) {
        const plane = sectorDrawPlane(path[i - 1][0], path[i - 1][1]);
        sum += Math.hypot(...plane.xy(path[i]));
    }
    return sum;
}

// How far off the line somebody is, and how much of it is still ahead of them.
function sectorPathProgress(path, lat, lng) {
    if (!path || path.length < 2) return null;
    const plane = sectorDrawPlane(lat, lng);
    let best = null, done = 0;
    for (let i = 1; i < path.length; i++) {
        const a = plane.xy(path[i - 1]), b = plane.xy(path[i]);
        const len = Math.hypot(b[0] - a[0], b[1] - a[1]);
        const [, , d, u] = sectorDrawNearest(a, b);
        if (!best || d < best.distanceM) best = {distanceM: d, walkedM: done + u * len};
        done += len;
    }
    return {distanceM: best.distanceM, remainingM: done - best.walkedM};
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = {sectorSnap, sectorPathLength, sectorPathProgress};
}
