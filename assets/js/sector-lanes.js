/*
 * Lanes of a search sector: the team stands in line, lane = people × spacing wide,
 * and walks it back and forth. Pure functions, computed wherever they are shown -
 * nothing about a single lane is stored (SAR phase 3).
 */
const laneUtils = typeof module !== 'undefined' && module.exports
    ? require('./war-room-utils.js')
    : {metersPerDegreeLat, metersPerDegreeLng};

const SECTOR_LANES_MAX = 200;
const SECTOR_DIR_KEYS = ['n', 'ne', 'e', 'se', 's', 'sw', 'w', 'nw'];

// Local metres (x east, y north) around the polygon.
function sectorPlane(geo) {
    const lat0 = geo.reduce((s, p) => s + p[0], 0) / geo.length;
    const lng0 = geo.reduce((s, p) => s + p[1], 0) / geo.length;
    const mLat = laneUtils.metersPerDegreeLat(lat0), mLng = laneUtils.metersPerDegreeLng(lat0);
    return {
        toXY: (lat, lng) => [(lng - lng0) * mLng, (lat - lat0) * mLat],
        toLatLng: (x, y) => [lat0 + y / mLat, lng0 + x / mLng],
    };
}

// s runs along the walking direction, c across it, to the walker's right.
function sectorToSC([x, y], bearingDeg) {
    const b = bearingDeg * Math.PI / 180;
    return [x * Math.sin(b) + y * Math.cos(b), x * Math.cos(b) - y * Math.sin(b)];
}
function sectorFromSC(s, c, bearingDeg) {
    const b = bearingDeg * Math.PI / 180;
    return [s * Math.sin(b) + c * Math.cos(b), s * Math.cos(b) - c * Math.sin(b)];
}

// The edge direction across which the sector is narrowest: the long side, and the fewest turns.
function sectorAutoBearing(xy) {
    let best = 0, bestSpan = Infinity;
    for (let i = 0; i < xy.length; i++) {
        const a = xy[i], z = xy[(i + 1) % xy.length];
        if (a[0] === z[0] && a[1] === z[1]) continue;
        const bearing = ((Math.round(Math.atan2(z[0] - a[0], z[1] - a[1]) * 180 / Math.PI) % 180) + 180) % 180;
        const cs = xy.map(p => sectorToSC(p, bearing)[1]);
        const span = Math.max(...cs) - Math.min(...cs);
        if (span < bestSpan - 0.5) { best = bearing; bestSpan = span; }
    }
    return best;
}

function sectorLanes(geo, widthM, bearingDeg) {
    if (!Array.isArray(geo) || geo.length < 3 || !(widthM > 0)) return null;
    const plane = sectorPlane(geo);
    const xy = geo.map(p => plane.toXY(p[0], p[1]));
    const bearing = bearingDeg === null || bearingDeg === undefined || bearingDeg === '' ? sectorAutoBearing(xy) : Number(bearingDeg);
    const sc = xy.map(p => sectorToSC(p, bearing));
    const cs = sc.map(p => p[1]);
    const cmin = Math.min(...cs), cmax = Math.max(...cs);
    // A sliver under a metre is not a lane of its own.
    const count = Math.max(1, Math.ceil((cmax - cmin - 1) / widthM));
    if (count > SECTOR_LANES_MAX) return {bearing, count, tooMany: true, lanes: []};
    const lanes = [];
    for (let i = 0; i < count; i++) {
        const from = cmin + i * widthM;
        const c = (from + (i === count - 1 ? cmax : from + widthM)) / 2;
        const cuts = [];
        sc.forEach(([s1, c1], j) => {
            const [s2, c2] = sc[(j + 1) % sc.length];
            if ((c1 <= c) !== (c2 <= c)) cuts.push(s1 + (c - c1) / (c2 - c1) * (s2 - s1));
        });
        cuts.sort((a, b) => a - b);
        const point = s => plane.toLatLng(...sectorFromSC(s, c, bearing));
        const segments = [];
        for (let k = 0; k + 1 < cuts.length; k += 2) segments.push([point(cuts[k]), point(cuts[k + 1])]);
        const back = i % 2 === 1;
        lanes.push({
            n: i + 1,
            bearing: back ? (bearing + 180) % 360 : bearing,
            segments: back ? segments.reverse().map(([a, b]) => [b, a]) : segments,
        });
    }
    return {bearing, count, tooMany: false, lanes};
}

function sectorNearestLane(result, lat, lng) {
    if (!result || !result.lanes.length) return null;
    const plane = sectorPlane([[lat, lng]]);
    let best = null;
    result.lanes.forEach(lane => lane.segments.forEach(([a, b]) => {
        const [ax, ay] = plane.toXY(a[0], a[1]), [bx, by] = plane.toXY(b[0], b[1]);
        const dx = bx - ax, dy = by - ay, l2 = dx * dx + dy * dy;
        const u = l2 ? Math.max(0, Math.min(1, -(ax * dx + ay * dy) / l2)) : 0;
        const d = Math.hypot(ax + u * dx, ay + u * dy);
        if (!best || d < best.distanceM) best = {lane, distanceM: d};
    }));
    return best;
}

function sectorDirKey(bearingDeg) {
    return SECTOR_DIR_KEYS[Math.round((((bearingDeg % 360) + 360) % 360) / 45) % 8];
}

// A small north-up drawing for the assign window; the first lane is the thick one.
function sectorLanesSvg(geo, result, size) {
    const plane = sectorPlane(geo);
    const xy = geo.map(p => plane.toXY(p[0], p[1]));
    const xs = xy.map(p => p[0]), ys = xy.map(p => p[1]);
    const minX = Math.min(...xs), maxY = Math.max(...ys);
    const w = Math.max(...xs) - minX, h = maxY - Math.min(...ys);
    const k = (size - 12) / Math.max(w, h, 1);
    const px = ([x, y]) => [(6 + (x - minX) * k).toFixed(1), (6 + (maxY - y) * k).toFixed(1)];
    const lines = ((result && result.lanes) || []).map(lane => lane.segments.map(([a, b]) => {
        const [x1, y1] = px(plane.toXY(a[0], a[1])), [x2, y2] = px(plane.toXY(b[0], b[1]));
        return `<line x1="${x1}" y1="${y1}" x2="${x2}" y2="${y2}" stroke="#0d6efd" stroke-width="${lane.n === 1 ? 3 : 1}"/>`;
    }).join('')).join('');
    return `<svg width="${(w * k + 12).toFixed(0)}" height="${(h * k + 12).toFixed(0)}" role="img">`
        + `<polygon points="${xy.map(p => px(p).join(',')).join(' ')}" fill="none" stroke="#6c757d" stroke-width="1.5"/>${lines}</svg>`;
}

// What «Τέλος τομέα» writes into the status history.
function sectorFinishNote(answers, tr) {
    const parts = [];
    if (answers.found) parts.push(tr(answers.found === 'yes' ? 'sector.finish.note_found' : 'sector.finish.note_nothing'));
    if (answers.kept) parts.push(tr(answers.kept === 'yes' ? 'sector.finish.note_kept' : 'sector.finish.note_not_kept'));
    const missed = String(answers.missed || '').trim();
    if (missed) parts.push(tr('sector.finish.note_missed', {text: missed}));
    return parts.join(' ').slice(0, 500);
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = {sectorLanes, sectorNearestLane, sectorDirKey, sectorLanesSvg, sectorFinishNote};
}
