/*
 * The year's footprint video: a canvas film drawn from one volunteer's numbers,
 * played to music. Used by the dashboard (card, popup, full-screen player) and
 * by the public share page. Numbers and rules: includes/footprint.php.
 *
 * Configuration is the JSON in #fp-config:
 *   assets, version, music              where the photos and the track are
 *   api, csrf                           dashboard only
 *   data                                public page only (dashboard fetches it)
 *   shareUrl, sharing                   the public link, and whether links are allowed
 */
(function () {
'use strict';

const configEl = document.getElementById('fp-config');
if (!configEl) return;
const cfg = JSON.parse(configEl.textContent);

/* ---------- drawing helpers ---------- */
const clamp = (v, a = 0, b = 1) => Math.min(b, Math.max(a, v));
const out = x => 1 - Math.pow(1 - clamp(x), 3);
const expo = x => x >= 1 ? 1 : 1 - Math.pow(2, -10 * clamp(x));
const io = (p, delay = 0, dur = .8) => out((p - delay) / dur);
const lerp = (a, b, t) => a + (b - a) * t;
const rnd = n => { const x = Math.sin(n * 127.1 + 311.7) * 43758.5453; return x - Math.floor(x); };
const fmt = n => Math.round(n).toLocaleString('el-GR');
const count = (n, p, delay = 0, dur = 2) => fmt(n * expo((p - delay) / dur));
const some = n => Math.round(n) > 0;
const plural = (n, one, many) => Math.round(n) === 1 ? one : many;
const UI = 'Commissioner, system-ui, sans-serif';
const MONTHS = ['Ιανουάριος', 'Φεβρουάριος', 'Μάρτιος', 'Απρίλιος', 'Μάιος', 'Ιούνιος', 'Ιούλιος', 'Αύγουστος', 'Σεπτέμβριος', 'Οκτώβριος', 'Νοέμβριος', 'Δεκέμβριος'];
const INITIALS = ['Ι', 'Φ', 'Μ', 'Α', 'Μ', 'Ι', 'Ι', 'Α', 'Σ', 'Ο', 'Ν', 'Δ'];

function text(c, str, x, y, size, o = {}) {
  c.save();
  const set = s => { c.font = `${o.weight || 400} ${s}px ${UI}`; };
  set(size);
  if (o.max) {
    const w = c.measureText(str).width;
    if (w > o.max) { size *= o.max / w; set(size); }
  }
  c.textAlign = o.align || 'center';
  c.textBaseline = 'middle';
  c.globalAlpha *= o.a === undefined ? 1 : clamp(o.a);
  c.shadowColor = o.glow || 'rgba(0,0,0,.85)';
  c.shadowBlur = size * (o.glow ? .45 : .3);
  c.fillStyle = o.color || '#fff';
  c.fillText(str, x, y);
  c.restore();
}
/* text that rises into place */
function rise(c, str, x, y, size, p, delay, o = {}) {
  const k = io(p, delay, .9);
  text(c, str, x, y + (1 - k) * size * .6, size, { ...o, a: k * (o.a ?? 1) });
}
function dot(c, x, y, r, color, a = 1) {
  c.save(); c.globalAlpha *= clamp(a); c.fillStyle = color;
  c.beginPath(); c.arc(x, y, Math.max(0, r), 0, 7); c.fill(); c.restore();
}
function box(c, x, y, w, h, r) {
  r = Math.max(0, Math.min(r, w / 2, h / 2));
  c.beginPath();
  c.moveTo(x + r, y);
  c.arcTo(x + w, y, x + w, y + h, r);
  c.arcTo(x + w, y + h, x, y + h, r);
  c.arcTo(x, y + h, x, y, r);
  c.arcTo(x, y, x + w, y, r);
  c.closePath();
}
function fireworks(c, w, h, p, s, colors) {
  for (let k = 0; k < 14; k++) {
    const t = p - k * .55 - .2;
    if (t < 0 || t > 2.2) continue;
    const cx = w * (.1 + .8 * rnd(k)), cy = h * (.12 + .4 * rnd(k + 40)), col = colors[k % colors.length];
    for (let i = 0; i < 46; i++) {
      const an = i / 46 * 6.283 + rnd(k * 50 + i), sp = s * (.12 + .16 * rnd(k * 99 + i)), d = sp * out(t / 1.6);
      dot(c, cx + Math.cos(an) * d, cy + Math.sin(an) * d + s * .05 * t * t, s * .005 * (1 - t / 2.4), col, 1 - t / 2.2);
    }
  }
}
/* points that spell a string, for the particle year */
let spelled = {};
function textPoints(str) {
  if (spelled[str]) return spelled[str];
  const cv = document.createElement('canvas');
  cv.width = 900; cv.height = 300;
  const g = cv.getContext('2d');
  g.font = `800 250px ${UI}`; g.textAlign = 'center'; g.textBaseline = 'middle'; g.fillStyle = '#fff';
  g.fillText(str, 450, 160);
  const d = g.getImageData(0, 0, 900, 300).data, pts = [];
  for (let y = 0; y < 300; y += 8) for (let x = 0; x < 900; x += 8) if (d[(y * 900 + x) * 4 + 3] > 128) pts.push([(x - 450) / 900, (y - 150) / 900]);
  return (spelled[str] = pts);
}
function particleText(c, str, cx, cy, width, p, delay, color, w, h) {
  textPoints(str).forEach(([x, y], i) => {
    const k = expo((p - delay - rnd(i) * .7) / 1.6), tw = Math.sin(p * 3 + i) * .25 + .85;
    dot(c, lerp(rnd(i + 7) * w, cx + x * width, k), lerp(rnd(i + 13) * h, cy + y * width, k), width * .0046 * tw + .4, color, .15 + .85 * k);
  });
}

/* ---------- the team's photos ---------- */
const SHOTS = {
  title: [['title', .55, .4]],
  hours: [['hours-1', .65, .4], ['hours-2', .5, .5]],
  missions: [['missions-1', .3, .55], ['missions-2', .55, .5]],
  nights: [['nights', .4, .5]],
  training: [['training-1', .5, .6], ['training-2', .5, .6]],
  summary: [['title', .45, .35]],
  team: [['team-1', .5, .5], ['team-2', .5, .55]],
  thanks: [['team', .5, .5]],
  newyear: [['newyear', .35, .5]]
};
const images = {};
function photo(name) {
  if (!images[name]) {
    const im = new Image();
    im.src = `${cfg.assets}/images/footprint/${name}.jpg?v=${cfg.version}`;
    images[name] = im;
  }
  return images[name];
}
/* slow zoom and drift; false while the file is still loading */
function shot(c, w, h, [name, fx, fy], t, dir, a) {
  const im = photo(name);
  if (!im.complete || !im.naturalWidth) return false;
  const k = Math.max(w / im.naturalWidth, h / im.naturalHeight) * (1.04 + .014 * t), iw = im.naturalWidth * k, ih = im.naturalHeight * k;
  c.save(); c.globalAlpha = clamp(a);
  c.drawImage(im, clamp(w / 2 - fx * iw + dir * t * w * .005, w - iw, 0), clamp(h / 2 - fy * ih, h - ih, 0), iw, ih);
  c.restore();
  return true;
}
function backdrop(c, w, h, scenes, i, p) {
  const [id, d] = scenes[i], list = SHOTS[id], each = d / list.length, j = Math.min(list.length - 1, Math.floor(p / each)), q = p - j * each;
  let under = false;
  if (q < .6) {
    if (j > 0) under = shot(c, w, h, list[j - 1], each + q, j % 2 ? 1 : -1, 1);
    else if (i > 0) {
      const [pid, pd] = scenes[i - 1], l = SHOTS[pid];
      under = shot(c, w, h, l[l.length - 1], pd / l.length + q, 1, 1);
    }
  }
  return shot(c, w, h, list[j], q, j % 2 ? -1 : 1, under ? q / .6 : 1) || under;
}
const veil = (c, w, h, color, a = 1) => { c.save(); c.globalAlpha = a; c.fillStyle = color; c.fillRect(0, 0, w, h); c.restore(); };

/* ---------- Crete ---------- */
const CRETE = [[23.52,35.29],[23.58,35.60],[23.68,35.52],[23.74,35.69],[23.78,35.52],[23.92,35.53],[24.03,35.52],[24.07,35.59],[24.17,35.60],[24.20,35.54],[24.13,35.48],[24.27,35.45],[24.30,35.36],[24.48,35.37],[24.68,35.43],[24.92,35.42],[25.00,35.40],[25.13,35.34],[25.30,35.33],[25.47,35.31],[25.60,35.30],[25.72,35.34],[25.73,35.24],[25.72,35.12],[25.82,35.11],[25.90,35.17],[26.02,35.22],[26.15,35.20],[26.27,35.26],[26.32,35.32],[26.29,35.15],[26.26,35.04],[26.10,35.00],[25.98,35.02],[25.75,35.00],[25.50,34.99],[25.20,34.95],[25.00,34.93],[24.80,34.93],[24.75,34.99],[24.74,35.08],[24.60,35.10],[24.40,35.18],[24.20,35.19],[24.00,35.22],[23.80,35.23],[23.65,35.24]];
const BASE = [25.13, 35.33];
function island(w, h) {
  const iw = Math.min(w * .94, h * 1.1), k = iw / 2.80, ox = (w - iw) / 2, oy = h * .56;
  return ([lo, la]) => [ox + (lo - 23.52) * k, oy - (la - 35.31) * k * 1.22];
}

/* The night map with the places and GPS tracks of the volunteer's own year. */
function nightMap(c, w, h, T, id, p, D, photoOn) {
  const s = Math.min(w, h), P = island(w, h);
  const dim = ['thanks', 'newyear', 'summary', 'team'].includes(id) ? .16 : (id === 'training' || id === 'nights') ? .35 : 1;

  c.save();
  c.globalAlpha = dim * (photoOn ? .6 : 1) * (id === 'title' ? io(p, 0, 1.6) : 1);
  c.beginPath();
  CRETE.forEach((q, i) => { const [x, y] = P(q); if (i) c.lineTo(x, y); else c.moveTo(x, y); });
  c.closePath();
  c.fillStyle = 'rgba(30,90,160,.22)'; c.fill();
  c.shadowColor = '#3fd0ff'; c.shadowBlur = s * .025; c.strokeStyle = '#58c8f0'; c.lineWidth = s * .0035; c.stroke();
  c.restore();

  const [rx, ry] = P(BASE), an = T * 1.3;
  for (let i = 0; i < 14; i++) {
    c.strokeStyle = `rgba(63,208,255,${.16 * (1 - i / 14) * dim})`; c.lineWidth = s * .012;
    c.beginPath(); c.moveTo(rx, ry); c.lineTo(rx + Math.cos(an - i * .05) * s * .32, ry + Math.sin(an - i * .05) * s * .32); c.stroke();
  }

  const points = D.me.points, tracks = D.me.tracks;
  const share = id === 'title' ? 0 : id === 'hours' ? io(p, .3, 6) * .5 : id === 'missions' ? .5 + io(p, .2, 4) * .5 : 1;
  const shown = share * (points.length + tracks.length);
  const colors = ['#ffb020', '#4ee6a8', '#ff5d6c'];
  c.save();
  c.lineCap = 'round'; c.lineJoin = 'round';
  for (let m = 0; m < Math.ceil(shown); m++) {
    const k = clamp(shown - m), col = colors[m % colors.length];
    c.strokeStyle = col; c.shadowColor = col; c.shadowBlur = s * .02;
    if (m < points.length) {
      const [x, y] = P(points[m]), mx = (rx + x) / 2, my = (ry + y) / 2 - Math.abs(x - rx) * .18 - s * .02;
      c.globalAlpha = dim * .55; c.lineWidth = s * .002;
      c.beginPath(); c.moveTo(rx, ry);
      for (let j = 1; j <= 24 * k; j++) {
        const t = j / 24, u = 1 - t;
        c.lineTo(u * u * rx + 2 * u * t * mx + t * t * x, u * u * ry + 2 * u * t * my + t * t * y);
      }
      c.stroke();
      if (k > .9) dot(c, x, y, s * .007 * (1 + .3 * Math.sin(T * 5 + m)), '#fff', dim);
    } else {
      const track = tracks[m - points.length];
      c.globalAlpha = dim * .95; c.lineWidth = s * .004;
      c.beginPath();
      track.slice(0, Math.max(2, Math.ceil(track.length * k))).forEach((q, i) => { const [x, y] = P(q); if (i) c.lineTo(x, y); else c.moveTo(x, y); });
      c.stroke();
    }
  }
  c.restore();
}

/* ---------- tiles for the personal recap and the team totals ---------- */
const mine = D => [
  [D.me.hours, 'ώρα προσφοράς', 'ώρες προσφοράς'],
  [D.me.missions, 'αποστολή', 'αποστολές'],
  [D.me.drills, 'εκπαίδευση', 'εκπαιδεύσεις'],
  [D.me.drillHours, 'ώρα εκπαίδευσης', 'ώρες εκπαίδευσης'],
  [D.me.nights, 'νύχτα στο πόδι', 'νύχτες στο πόδι'],
  [D.me.certs, 'νέο πιστοποιητικό', 'νέα πιστοποιητικά']
].filter(([v]) => some(v)).map(([v, one, many]) => [v, plural(v, one, many)]);

const ours = D => [
  [D.team.hours, plural(D.team.hours, 'ώρα εθελοντισμού', 'ώρες εθελοντισμού')],
  [D.team.missions, plural(D.team.missions, 'αποστολή', 'αποστολές')],
  [D.team.people, plural(D.team.people, 'εθελοντής', 'εθελοντές')],
  ...D.team.kinds.filter(([name]) => name !== 'Λοιπές').map(([name, n]) => [n, name])
].filter(([v]) => some(v));

function tiles(c, w, h, p, items, y0, y1) {
  const n = items.length, wide = w >= h, s = Math.min(w, h), gap = s * .025;
  const cols = wide ? (n === 4 ? 2 : Math.min(3, n)) : (n < 3 ? 1 : 2);
  const rows = Math.ceil(n / cols), aw = Math.min(w * .9, h * 1.5), tw = (aw - gap * (cols - 1)) / cols;
  const th = Math.min((h * (y1 - y0) - gap * (rows - 1)) / rows, s * .3);
  const top = h * y0 + (h * (y1 - y0) - rows * th - (rows - 1) * gap) / 2;
  items.forEach(([v, label], i) => {
    const delay = .5 + i * .25, k = io(p, delay, .7);
    if (k <= 0) return;
    const row = Math.floor(i / cols), inRow = row === rows - 1 ? n - row * cols : cols;
    const x = (w - inRow * tw - (inRow - 1) * gap) / 2 + (i % cols) * (tw + gap) + tw / 2;
    c.save();
    c.globalAlpha *= k;
    c.translate(x, top + row * (th + gap) + th / 2);
    c.scale(.85 + .15 * k, .85 + .15 * k);
    box(c, -tw / 2, -th / 2, tw, th, s * .025);
    c.fillStyle = 'rgba(5,18,42,.76)'; c.fill();
    c.strokeStyle = 'rgba(88,200,240,.5)'; c.lineWidth = 1.5; c.stroke();
    text(c, count(v, p, delay, 1.8), 0, -th * .12, Math.min(th * .52, tw * .34), { weight: 800, color: '#ffb020', max: tw * .9 });
    text(c, label, 0, th * .29, Math.min(th * .19, tw * .11), { weight: 600, color: '#d5ecff', max: tw * .9 });
    c.restore();
  });
}

/* ---------- scenes ---------- */
const SCENE = {
  title(c, w, h, p, s, D) {
    const k = expo(p / 1.8);
    text(c, String(D.year), w / 2, h * .25, s * .3 * (1.5 - .5 * k), { weight: 800, a: k, glow: '#3fd0ff', max: w * .92 });
    rise(c, `${D.name}, αυτή ήταν η χρονιά σου`, w / 2, h * .43, s * .052, p, 1.4, { weight: 600, max: w * .9, color: '#bfe9ff' });
  },
  hours(c, w, h, p, s, D) {
    text(c, count(D.me.hours, p, .2, 3), w / 2, h * .2, s * .24, { weight: 800, color: '#ffb020', glow: '#ff8a00', max: w * .92 });
    rise(c, plural(D.me.hours, 'ώρα προσφοράς', 'ώρες προσφοράς'), w / 2, h * .34, s * .05, p, .6, { weight: 600 });
    const most = Math.max(...D.me.months), best = D.me.months.indexOf(most);
    const bw = Math.min(w * .84, s * 1.2), x0 = (w - bw) / 2, base = h * .87;
    D.me.months.forEach((v, i) => {
      const k = io(p, 2 + i * .14, .7), bh = most ? v / most * h * .18 * k : 0, x = x0 + i * bw / 12;
      c.fillStyle = i === best ? '#ffb020' : 'rgba(88,200,240,.75)';
      box(c, x + bw / 60, base - bh, bw / 12 - bw / 30, bh, s * .008); c.fill();
      text(c, INITIALS[i], x + bw / 24, base + s * .03, s * .027, { color: '#8fb4d6', a: k });
    });
    if (some(most)) rise(c, `Πιο δυνατός μήνας: ${MONTHS[best]}, ${fmt(most)} ${plural(most, 'ώρα', 'ώρες')}`, w / 2, h * .945, s * .034, p, 4.4, { max: w * .9, color: '#ffd58a' });
  },
  missions(c, w, h, p, s, D) {
    text(c, count(D.me.missions, p, .2, 2.5), w / 2, h * .2, s * .24, { weight: 800, glow: '#3fd0ff' });
    rise(c, plural(D.me.missions, 'αποστολή στο πεδίο', 'αποστολές στο πεδίο'), w / 2, h * .34, s * .05, p, .5, { weight: 600 });
    const colors = ['#ffb020', '#4ee6a8', '#ff5d6c', '#7fd8ff'];
    D.me.kinds.forEach(([name, n], i) => rise(c, `●  ${n}  ${name}`, w / 2, h * (.76 + i * .058), s * .037, p, 2 + i * .6, { color: colors[i % 4], weight: 600, max: w * .9 }));
  },
  nights(c, w, h, p, s, D) {
    const k = io(p, 0, 1.4), my = lerp(h * .3, h * .16, k);
    dot(c, w / 2, my, s * .075, '#f4efd2', k);
    if (some(D.me.nights)) dot(c, w / 2 + s * .035, my - s * .02, s * .068, '#081a35', k);
    const lines = [];
    if (some(D.me.nights)) lines.push([`${D.me.nights} ${plural(D.me.nights, 'νύχτα που δεν κοιμήθηκες', 'νύχτες που δεν κοιμήθηκες')}`, '#fff']);
    if (some(D.me.weekends)) lines.push([`${D.me.weekends} ${plural(D.me.weekends, 'Σαββατοκύριακο που χάρισες', 'Σαββατοκύριακα που χάρισες')}`, '#ffb020']);
    lines.forEach(([line, color], i) => rise(c, line, w / 2, h * (.4 + i * .12), s * .06, p, .8 + i * 1.2, { weight: 800, max: w * .9, color }));
  },
  training(c, w, h, p, s, D) {
    const me = D.me, certs = `${me.certs} ${plural(me.certs, 'νέο πιστοποιητικό', 'νέα πιστοποιητικά')}`;
    rise(c, 'Και δεν σταμάτησες να μαθαίνεις', w / 2, h * .13, s * .05, p, 0, { weight: 600, max: w * .9, color: '#bfe9ff' });
    if (!some(me.drills)) {
      rise(c, certs, w / 2, h * .45, s * .09, p, .8, { weight: 800, max: w * .9, color: '#4ee6a8' });
      return;
    }
    let head = `${count(me.drills, p, .4, 1.8)} ${plural(me.drills, 'εκπαίδευση', 'εκπαιδεύσεις')}`;
    if (some(me.drillHours)) head += ` · ${count(me.drillHours, p, .4, 2.2)} ${plural(me.drillHours, 'ώρα', 'ώρες')}`;
    text(c, head, w / 2, h * .25, s * .075, { weight: 800, color: '#4ee6a8', glow: '#1fbf85', max: w * .92, a: io(p, .3) });
    const cw = Math.min(w * .86, s * .95);
    me.courses.forEach((name, i) => {
      const k = io(p, 1.6 + i * .8, .8), y = h * (.38 + i * .105), x = (w - cw) / 2 + (1 - k) * w * .4;
      c.save(); c.globalAlpha *= k; c.fillStyle = 'rgba(20,60,100,.82)';
      box(c, x, y - h * .042, cw, h * .084, s * .02); c.fill();
      dot(c, x + s * .055, y, s * .024, '#4ee6a8');
      text(c, '✓', x + s * .055, y, s * .032, { color: '#04101f', weight: 800 });
      text(c, name, x + s * .1, y, s * .038, { align: 'left', weight: 600, max: cw - s * .13 });
      c.restore();
    });
    const foot = [];
    if (me.moreCourses > 0) foot.push(`και ${me.moreCourses} ακόμη`);
    if (some(me.certs)) foot.push(certs);
    if (foot.length) rise(c, foot.join(' · '), w / 2, h * .9, s * .04, p, 5.2, { max: w * .9, color: '#ffd58a', weight: 600 });
  },
  summary(c, w, h, p, s, D) {
    rise(c, 'Η χρονιά σου με μια ματιά', w / 2, h * .13, s * .065, p, 0, { weight: 800, max: w * .9 });
    tiles(c, w, h, p, mine(D), .23, .84);
    if (some(D.me.weekends)) rise(c, `και ${D.me.weekends} ${plural(D.me.weekends, 'Σαββατοκύριακο', 'Σαββατοκύριακα')} που χάρισες`, w / 2, h * .92, s * .045, p, 2.8, { weight: 600, color: '#ffd58a', max: w * .9 });
  },
  team(c, w, h, p, s, D) {
    rise(c, 'Και όλοι μαζί, η ομάδα μας', w / 2, h * .13, s * .065, p, 0, { weight: 800, max: w * .9 });
    tiles(c, w, h, p, ours(D), .23, .84);
    if (some(D.team.drills)) {
      let line = `${D.team.drills} ${plural(D.team.drills, 'εκπαίδευση', 'εκπαιδεύσεις')}`;
      if (some(D.team.drillHours)) line += ` · ${fmt(D.team.drillHours)} ${plural(D.team.drillHours, 'ώρα', 'ώρες')} εκπαίδευσης`;
      rise(c, line, w / 2, h * .92, s * .045, p, 3, { weight: 600, color: '#4ee6a8', max: w * .92 });
    }
  },
  thanks(c, w, h, p, s) {
    for (let i = 0; i < 150; i++) {
      const a = i / 150 * 6.283, hx = 16 * Math.sin(a) ** 3, hy = -(13 * Math.cos(a) - 5 * Math.cos(2 * a) - 2 * Math.cos(3 * a) - Math.cos(4 * a));
      const k = expo((p - rnd(i) * .8) / 2), beat = 1 + .035 * Math.max(0, Math.sin(p * 5));
      dot(c, lerp(rnd(i) * w, w / 2 + hx * s * .0105 * beat, k), lerp(rnd(i + 3) * h, h * .28 + hy * s * .0105 * beat, k), s * .006, '#ff5d6c', .4 + .6 * k);
    }
    rise(c, 'Είσαι ο ήρωάς μας.', w / 2, h * .62, s * .11, p, 1.4, { weight: 800, max: w * .92, glow: '#ff5d6c' });
    rise(c, 'Σε ευχαριστούμε για όλη τη στήριξη.', w / 2, h * .75, s * .052, p, 3, { weight: 600, max: w * .92 });
  },
  newyear(c, w, h, p, s, D) {
    const next = String(D.year + 1);
    fireworks(c, w, h, p, s, ['#ffb020', '#4ee6a8', '#ff5d6c', '#7fd8ff']);
    particleText(c, next, w / 2, h * .34, Math.min(w * 1.05, s * 1.3), p, 0, '#ffe2a0', w, h);
    rise(c, 'Καλή χρονιά!', w / 2, h * .57, s * .09, p, 2, { weight: 800, max: w * .9 });
    rise(c, `Καλό ${next}, με υγεία, δύναμη`, w / 2, h * .68, s * .048, p, 3, { max: w * .92, color: '#bfe9ff' });
    rise(c, 'και πάντα ασφαλείς επιστροφές.', w / 2, h * .75, s * .048, p, 3.5, { max: w * .92, color: '#bfe9ff' });
    rise(c, D.org, w / 2, h * .9, s * .038, p, 4, { weight: 800, color: '#ffd58a', max: w * .9 });
  }
};

/* Which scenes this volunteer's film has: nothing is shown as a zero. */
function film(D) {
  const me = D.me;
  const scenes = [
    ['title', 5, true],
    ['hours', 8, some(me.hours)],
    ['missions', 7, some(me.missions)],
    ['nights', 5.5, some(me.nights) || some(me.weekends)],
    ['training', 9, some(me.drills) || some(me.certs)],
    ['summary', 8, mine(D).length > 1],
    ['team', 9, some(D.team.hours) || some(D.team.missions)],
    ['thanks', 7, true],
    ['newyear', 9, true]
  ].filter(s => s[2]);
  const start = [];
  let total = 0;
  scenes.forEach(s => { start.push(total); total += s[1]; });
  return { D, scenes, start, total };
}

function draw(cv, F, T) {
  const dpr = Math.min(window.devicePixelRatio || 1, 2), w = cv.clientWidth, h = cv.clientHeight;
  if (!w || !h) return;
  if (cv.width !== Math.round(w * dpr) || cv.height !== Math.round(h * dpr)) {
    cv.width = Math.round(w * dpr); cv.height = Math.round(h * dpr);
  }
  const c = cv.getContext('2d');
  c.setTransform(dpr, 0, 0, dpr, 0, 0);
  let i = F.scenes.length - 1;
  while (i > 0 && T < F.start[i]) i--;
  const [id, d] = F.scenes[i], p = T - F.start[i], s = Math.min(w, h);

  const g = c.createRadialGradient(w / 2, h * .6, 0, w / 2, h * .6, Math.max(w, h));
  g.addColorStop(0, '#0c2344'); g.addColorStop(1, '#030611');
  c.fillStyle = g; c.fillRect(0, 0, w, h);
  const photoOn = backdrop(c, w, h, F.scenes, i, p);
  if (photoOn) {
    veil(c, w, h, '#04102a', lerp(.22, .6, io(p, .5, 1.6)));
    const v = c.createRadialGradient(w / 2, h / 2, s * .2, w / 2, h / 2, Math.max(w, h) * .7);
    v.addColorStop(0, 'rgba(3,6,17,0)'); v.addColorStop(1, 'rgba(3,6,17,.75)');
    veil(c, w, h, v);
  }
  c.strokeStyle = 'rgba(110,170,255,.07)'; c.lineWidth = 1;
  const gap = s * .09;
  for (let x = (T * 6) % gap; x < w; x += gap) { c.beginPath(); c.moveTo(x, 0); c.lineTo(x, h); c.stroke(); }
  for (let y = 0; y < h; y += gap) { c.beginPath(); c.moveTo(0, y); c.lineTo(w, y); c.stroke(); }
  nightMap(c, w, h, T, id, p, F.D, photoOn);

  c.save();
  if (i < F.scenes.length - 1) c.globalAlpha = clamp((d - p) / .45);
  SCENE[id](c, w, h, p, s, F.D);
  c.restore();
}

/* ---------- the picture Facebook shows next to the link ---------- */
async function previewImage(D) {
  const im = photo('title');
  await im.decode().catch(() => {});
  if (document.fonts) await document.fonts.load(`800 40px ${UI}`, 'Αβ2027').catch(() => {});
  const cv = document.createElement('canvas'), w = 1200, h = 630;
  cv.width = w; cv.height = h;
  const c = cv.getContext('2d');
  c.fillStyle = '#04102a'; c.fillRect(0, 0, w, h);
  if (im.naturalWidth) shot(c, w, h, ['title', .55, .4], 0, 1, 1);
  const g = c.createLinearGradient(0, 0, 0, h);
  g.addColorStop(0, 'rgba(3,6,17,.55)'); g.addColorStop(1, 'rgba(3,6,17,.92)');
  veil(c, w, h, g);
  text(c, `ΤΟ ΑΠΟΤΥΠΩΜΑ ΜΟΥ ${D.year}`, w / 2, 90, 46, { weight: 800, color: '#7fd8ff', max: w - 100 });
  text(c, D.name, w / 2, 190, 110, { weight: 800, max: w - 100 });
  let items = mine(D).slice(0, 4);
  if (!items.length) items = ours(D).slice(0, 3);
  const tw = 250, gap = 24, x0 = (w - items.length * tw - (items.length - 1) * gap) / 2;
  items.forEach(([v, label], i) => {
    const x = x0 + i * (tw + gap);
    box(c, x, 285, tw, 170, 20);
    c.fillStyle = 'rgba(5,18,42,.82)'; c.fill();
    c.strokeStyle = 'rgba(88,200,240,.6)'; c.lineWidth = 2; c.stroke();
    text(c, fmt(v), x + tw / 2, 352, 82, { weight: 800, color: '#ffb020', max: tw - 24 });
    text(c, label, x + tw / 2, 420, 26, { weight: 600, color: '#d5ecff', max: tw - 24 });
  });
  text(c, D.org, 60, 560, 44, { weight: 800, color: '#ffd58a', align: 'left', max: 620 });
  box(c, w - 390, 522, 330, 76, 38);
  c.fillStyle = '#fff'; c.fill();
  text(c, '▶ Δες το βίντεο', w - 225, 561, 32, { weight: 800, color: '#04102a', glow: 'transparent' });
  return cv.toDataURL('image/jpeg', .86);
}

/* ---------- talking to the server ---------- */
function post(action, extra = {}) {
  return fetch(`${cfg.api}?action=${action}`, {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': cfg.csrf },
    body: JSON.stringify(extra)
  }).then(r => r.json().then(j => { if (!r.ok) throw new Error(j.error || r.status); return j; }));
}

/* ---------- the full-screen player ---------- */
const el = (tag, cls, label) => {
  const node = document.createElement(tag);
  if (cls) node.className = cls;
  if (label !== undefined) node.textContent = label;
  return node;
};

let current = null;       // the film, once the numbers are here
let shareUrl = cfg.shareUrl || null;
let player = null;
const waiting = [];

function whenFilm(fn) { if (current) fn(current); else waiting.push(fn); }
function setData(data) {
  current = film(data);
  Object.values(SHOTS).forEach(list => list.forEach(([name]) => photo(name)));
  waiting.splice(0).forEach(fn => fn(current));
}

function openPlayer({ standalone = false, autoplay = false } = {}) {
  if (player) return;
  const root = el('div', 'fp-overlay');
  root.setAttribute('role', 'dialog');
  root.setAttribute('aria-label', 'Το αποτύπωμα της χρονιάς');
  const stage = el('div', 'fp-stage'), cv = el('canvas'), segs = el('div', 'fp-segs'),
    big = el('button', 'fp-big', '▶ Παίξε με μουσική'), loading = el('div', 'fp-loading', 'Φόρτωση…'),
    bar = el('div', 'fp-bar'), pauseBtn = el('button', '', '❚❚ Παύση'), muteBtn = el('button', '', '🔊 Ήχος'),
    restartBtn = el('button', '', '↻ Από την αρχή'), shareBtn = el('button', 'fp-share-btn', 'Κοινοποίηση'),
    closeBtn = el('button', 'fp-close', '✕'), panel = el('div', 'fp-panel');
  closeBtn.setAttribute('aria-label', 'Κλείσιμο');
  [big, pauseBtn, muteBtn, restartBtn, shareBtn, closeBtn].forEach(b => { b.type = 'button'; });
  panel.hidden = true;
  stage.append(cv, segs, big, loading, panel);
  bar.append(pauseBtn, muteBtn, restartBtn);
  if (cfg.sharing) bar.append(shareBtn);
  root.append(stage, bar);
  if (!standalone) root.append(closeBtn);
  document.body.append(root);
  document.body.classList.add('fp-open');

  const audio = new Audio(cfg.music);
  audio.preload = 'auto';
  let T = 0, playing = false, muted = false, last = 0, frame = 0, watched = false;

  const ui = () => {
    big.hidden = !current || playing || (T > 0 && T < current.total);
    big.textContent = current && T >= current.total ? '↻ Παίξε ξανά' : '▶ Παίξε με μουσική';
    pauseBtn.textContent = playing ? '❚❚ Παύση' : (current && T > 0 && T < current.total ? '▶ Συνέχεια' : '▶ Παίξε');
    muteBtn.textContent = muted ? '🔇 Χωρίς ήχο' : '🔊 Ήχος';
    loading.hidden = !!current;
  };
  const play = from => {
    T = from;
    playing = true;
    panel.hidden = true;
    try { audio.currentTime = T; } catch (e) { /* not loaded yet: it starts at 0 */ }
    audio.volume = 1;
    audio.play().catch(() => {});
    if (!watched && cfg.api) { watched = true; post('watched').catch(() => {}); }
    ui();
  };
  const pause = () => { playing = false; audio.pause(); ui(); };

  const tick = now => {
    const dt = Math.min((now - last) / 1000, .1) || 0;
    last = now;
    if (current) {
      if (playing) {
        // The music is the clock; if it cannot play, the frames are.
        if (!audio.paused && !audio.seeking && audio.currentTime > 0) T = audio.currentTime;
        else if (audio.paused || audio.readyState > 2) T += dt;
        if (T >= current.total) { T = current.total; pause(); }
        else audio.volume = clamp((current.total - T) / 3);
      }
      // Before the first press the finished opening scene stands as a poster.
      draw(cv, current, !playing && T === 0 ? 4.2 : Math.min(T, current.total - .01));
      [...segs.children].forEach((b, i) => { b.lastChild.style.width = clamp((T - current.start[i]) / current.scenes[i][1]) * 100 + '%'; });
    }
    frame = requestAnimationFrame(tick);
  };

  big.onclick = () => play(0);
  pauseBtn.onclick = () => { if (playing) pause(); else play(current && T < current.total ? T : 0); };
  muteBtn.onclick = () => { muted = !muted; audio.muted = muted; ui(); };
  restartBtn.onclick = () => play(0);
  shareBtn.onclick = () => {
    if (!current) return;
    if (!panel.hidden) { panel.hidden = true; return; }
    pause();
    big.hidden = true;
    fillShare(panel, () => { panel.hidden = true; ui(); });
    panel.hidden = false;
  };

  const close = () => {
    cancelAnimationFrame(frame);
    audio.pause();
    root.remove();
    document.body.classList.remove('fp-open');
    window.removeEventListener('popstate', close);
    document.removeEventListener('keydown', keys);
    player = null;
  };
  const keys = e => {
    if (e.key === 'Escape' && !standalone) closeBtn.click();
    else if (e.code === 'Space' && e.target === document.body) { e.preventDefault(); pauseBtn.click(); }
  };
  document.addEventListener('keydown', keys);
  if (!standalone) {
    // The phone's back button closes the video rather than leaving the page.
    history.pushState({ footprint: true }, '');
    window.addEventListener('popstate', close);
    closeBtn.onclick = () => history.back();
  }
  player = { close };

  whenFilm(F => {
    F.scenes.forEach((scene, i) => {
      const b = el('button');
      b.type = 'button';
      b.innerHTML = '<i></i><b></b>';
      b.setAttribute('aria-label', 'Σκηνή ' + (i + 1));
      b.onclick = () => play(F.start[i]);
      segs.appendChild(b);
    });
    if (playing) play(0);
    ui();
  });

  if (autoplay) play(0); else ui();
  frame = requestAnimationFrame(tick);
}

/* ---------- sharing ---------- */
function fillShare(panel, done) {
  panel.textContent = '';
  const card = el('div', 'fp-panel-card'), shut = el('button', 'fp-panel-shut', '✕');
  shut.type = 'button';
  shut.setAttribute('aria-label', 'Κλείσιμο κοινοποίησης');
  shut.onclick = done;
  card.append(shut, el('h3', '', 'Μοιράσου τη χρονιά σου'));
  panel.append(card);

  if (!shareUrl) {
    card.append(el('p', '', 'Θα δημιουργηθεί δημόσιος σύνδεσμος με το βίντεό σου. Όποιος τον έχει βλέπει το μικρό σου όνομα, τους αριθμούς σου και τα σύνολα της ομάδας. Τον διαγράφεις όποτε θέλεις.'));
    const make = el('button', 'fp-primary', 'Δημιουργία συνδέσμου'), error = el('p', 'fp-error');
    make.type = 'button';
    make.onclick = async () => {
      make.disabled = true;
      make.textContent = 'Δημιουργείται…';
      try {
        const image = await previewImage(current.D);
        shareUrl = (await post('share_create', { image })).url;
        fillShare(panel, done);
      } catch (e) {
        make.disabled = false;
        make.textContent = 'Δημιουργία συνδέσμου';
        error.textContent = 'Δεν δημιουργήθηκε ο σύνδεσμος. Δοκίμασε ξανά.';
      }
    };
    card.append(make, error);
    return;
  }

  const link = (cls, label, href, download) => {
    const a = el('a', cls, label);
    a.href = href;
    if (download) a.setAttribute('download', download);
    else { a.target = '_blank'; a.rel = 'noopener'; }
    return a;
  };
  const enc = encodeURIComponent(shareUrl);
  const row = el('div', 'fp-row');
  row.append(
    link('fp-facebook', 'Facebook', `https://www.facebook.com/sharer/sharer.php?u=${enc}`),
    link('fp-whatsapp', 'WhatsApp', `https://wa.me/?text=${enc}`),
    link('fp-viber', 'Viber', `viber://forward?text=${enc}`)
  );
  if (navigator.share) {
    const more = el('button', '', 'Άλλη εφαρμογή…');
    more.type = 'button';
    more.onclick = () => navigator.share({ title: document.title, url: shareUrl }).catch(() => {});
    row.append(more);
  }
  const copy = el('button', '', 'Αντιγραφή συνδέσμου');
  copy.type = 'button';
  copy.onclick = () => navigator.clipboard.writeText(shareUrl)
    .then(() => { copy.textContent = 'Αντιγράφηκε ✓'; })
    .catch(() => window.prompt('Αντίγραψε τον σύνδεσμο:', shareUrl));
  row.append(copy, link('', 'Κατέβασμα εικόνας', `${shareUrl}&img=1&dl=1`, 'footprint.jpg'));
  card.append(row, el('p', 'fp-small', 'Για Instagram: κατέβασε την εικόνα και ανέβασέ την μαζί με τον σύνδεσμο.'));

  if (cfg.api) {
    const remove = el('button', 'fp-remove', 'Διαγραφή του δημόσιου συνδέσμου');
    remove.type = 'button';
    remove.onclick = () => {
      if (!window.confirm('Να διαγραφεί ο σύνδεσμος; Όσοι τον έχουν δεν θα βλέπουν πια το βίντεο.')) return;
      post('share_delete').then(() => { shareUrl = null; fillShare(panel, done); }).catch(() => window.alert('Δεν διαγράφηκε. Δοκίμασε ξανά.'));
    };
    card.append(remove);
  }
}

/* ---------- the dashboard card and popup, or the public page ---------- */
function summaryLine(D) {
  const items = mine(D).length ? mine(D) : ours(D);
  return items.slice(0, 3).map(([v, label]) => `${fmt(v)} ${label}`).join(' · ');
}

if (cfg.data) {
  setData(cfg.data);
  openPlayer({ standalone: true });
} else {
  const card = document.getElementById('fp-card'), modalEl = document.getElementById('fp-modal');
  const thumb = card && card.querySelector('canvas'), teaser = modalEl && modalEl.querySelector('canvas');

  document.querySelectorAll('[data-fp-play]').forEach(button => button.addEventListener('click', () => {
    if (modalEl && window.bootstrap) window.bootstrap.Modal.getOrCreateInstance(modalEl).hide();
    openPlayer({ autoplay: true });
  }));

  if (modalEl && window.bootstrap) window.bootstrap.Modal.getOrCreateInstance(modalEl).show();

  fetch(`${cfg.api}?action=data`, { credentials: 'same-origin' })
    .then(r => r.ok ? r.json() : Promise.reject(r.status))
    .then(json => {
      shareUrl = json.shareUrl;
      setData(json.data);
      if (card) card.querySelector('[data-fp-summary]').textContent = summaryLine(json.data);
      const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
      let clock = 0, last = 0;
      const loop = now => {
        clock += Math.min((now - last) / 1000, .1) || 0;
        last = now;
        // The card is a still picture; the popup loops the opening while it is up.
        if (thumb && !player) draw(thumb, current, 4.2);
        if (teaser && teaser.clientWidth && !player) draw(teaser, current, still ? 4.2 : clock % 4.8);
        if (!still && teaser && modalEl.classList.contains('show')) requestAnimationFrame(loop);
        else setTimeout(() => requestAnimationFrame(loop), 700);
      };
      requestAnimationFrame(loop);
    })
    .catch(() => {
      if (card) card.hidden = true;
      if (modalEl && window.bootstrap) window.bootstrap.Modal.getOrCreateInstance(modalEl).hide();
      if (player) player.close();
    });
}

if (document.fonts) {
  document.fonts.load(`800 40px ${UI}`, 'Αβ2027').then(() => { spelled = {}; }).catch(() => {});
}
})();
