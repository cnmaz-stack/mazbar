// Base de données de la caisse, hébergée sur Netlify (Netlify Blobs).
// Les données ne dépendent plus de la tablette : catalogue, commandes, pointages,
// code administrateur et nom de la caisse sont enregistrés ici.
//
// Accès :
//  - tout appel exige le code d'accès de la caisse (en-tête x-caisse-token = variable CAISSE_TOKEN) ;
//  - les actions « admin » exigent en plus l'empreinte du code administrateur (en-tête x-admin-hash),
//    vérifiée par le serveur ; 5 essais ratés verrouillent l'espace admin 5 minutes.
import crypto from "node:crypto";

const STORE_NAME = "mazbar";
const DAY = /^\d{4}-\d{2}-\d{2}$/;
const ID = /^[A-Za-z0-9_-]{6,64}$/;
const HASH = /^[A-Za-z0-9:_-]{4,100}$/;
const LOCK_AFTER = 5;
const LOCK_MS = 5 * 60 * 1000;
const MAX_CATALOGUE_BYTES = 200 * 1024;
const MAX_POINTAGE_BYTES = 100 * 1024;
const LIST_LIMIT = 1500;
const LIST_BYTES = 4 * 1024 * 1024;

class ApiError extends Error {
  constructor(status, code, message, extra) {
    super(message);
    this.status = status;
    this.code = code;
    this.extra = extra;
  }
}
const fail = (status, code, message, extra) => new ApiError(status, code, message, extra);

const reply = (status, body) =>
  new Response(JSON.stringify(body), {
    status,
    headers: { "content-type": "application/json; charset=utf-8", "cache-control": "no-store" },
  });

const safeEqual = (a, b) => {
  const x = Buffer.from(String(a || ""));
  const y = Buffer.from(String(b || ""));
  return x.length === y.length && crypto.timingSafeEqual(x, y);
};

const parisDay = (ts) =>
  new Intl.DateTimeFormat("en-CA", { timeZone: "Europe/Paris", year: "numeric", month: "2-digit", day: "2-digit" }).format(new Date(ts));

const slug = (s) =>
  String(s || "")
    .normalize("NFD")
    .replace(/[\u0300-\u036f]/g, "")
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, "-")
    .replace(/^-+|-+$/g, "")
    .slice(0, 30) || "caisse";

const int = (v, min, max) => {
  const n = Number(v);
  return Number.isInteger(n) && n >= min && n <= max ? n : null;
};

// --- écriture « lecture, modification, écriture » avec contrôle de version (ETag) -----------------
async function update(store, key, mutate, tries = 6) {
  for (let i = 0; i < tries; i++) {
    const cur = await store.getWithMetadata(key, { type: "json" });
    const next = mutate(cur ? cur.data : null);
    if (next === undefined) return false; // rien à changer
    const res = await store.setJSON(key, next, cur ? { onlyIfMatch: cur.etag } : { onlyIfNew: true });
    if (!res || res.modified !== false) return true;
  }
  throw fail(409, "conflict", "Écriture simultanée : réessayez dans un instant.");
}

async function readConfig(store) {
  return (await store.get("config", { type: "json" })) || {};
}

async function bumpFails(store) {
  let state = {};
  await update(store, "config", (cfg) => {
    const c = { ...(cfg || {}) };
    const now = Date.now();
    c.fails = (c.fails || 0) + 1;
    if (c.fails >= LOCK_AFTER) { c.lockedUntil = now + LOCK_MS; c.fails = 0; }
    state = { remaining: Math.max(0, LOCK_AFTER - c.fails), locked: !!c.lockedUntil && c.lockedUntil > now };
    return c;
  });
  return state;
}

function assertNotLocked(cfg) {
  const left = (cfg.lockedUntil || 0) - Date.now();
  if (left > 0) throw fail(429, "locked", "Trop d'essais : réessayez dans quelques minutes.", { retryAfter: Math.ceil(left / 1000) });
}

async function requireAdmin(store, req) {
  const cfg = await readConfig(store);
  if (!cfg.pinHash) throw fail(403, "no_pin", "Créez d'abord un code administrateur.");
  assertNotLocked(cfg);
  const got = req.headers.get("x-admin-hash") || "";
  if (!got) throw fail(403, "admin_required", "Code administrateur requis."); // pas une tentative : rien n'est compté
  if (!safeEqual(got, cfg.pinHash)) {
    await bumpFails(store);
    throw fail(403, "admin_required", "Code administrateur requis.");
  }
  return cfg;
}

// --- validation ------------------------------------------------------------------------------------
function cleanOrder(id, o) {
  if (!ID.test(String(id || ""))) throw fail(400, "bad_order", "Identifiant de commande invalide.");
  if (!o || typeof o !== "object" || !Array.isArray(o.items) || o.items.length < 1 || o.items.length > 80)
    throw fail(400, "bad_order", "Commande invalide.");
  const ts = int(o.ts, 1_500_000_000_000, 4_000_000_000_000);
  const total = int(o.total, 0, 100_000_000);
  if (ts === null || total === null) throw fail(400, "bad_order", "Commande invalide.");
  const items = o.items.map((i) => {
    const qty = int(i && i.qty, 1, 9999);
    const price = int(i && i.price, 0, 10_000_000);
    if (qty === null || price === null) throw fail(400, "bad_order", "Ligne de commande invalide.");
    return { name: String((i && i.name) || "").slice(0, 60), qty, price };
  });
  return {
    id,
    n: int(o.n, 0, 100_000_000) ?? 0,
    ts,
    items,
    total,
    method: String(o.method || "").slice(0, 40),
    paid: int(o.paid, 0, 100_000_000) ?? 0,
    change: int(o.change, 0, 100_000_000) ?? 0,
    ref: String(o.ref || "").slice(0, 64),
    device: String(o.device || "").slice(0, 40),
  };
}

function cleanCatalogue(c) {
  if (!c || !Array.isArray(c.categories) || !Array.isArray(c.drinks) || !c.categories.length)
    throw fail(400, "bad_catalogue", "Catalogue invalide.");
  const out = {
    categories: c.categories.slice(0, 60).map((x) => ({
      id: String(x.id || "").slice(0, 40),
      label: String(x.label || "").slice(0, 40),
      ico: String(x.ico || "").slice(0, 8),
      tint: String(x.tint || "").slice(0, 40),
    })),
    drinks: c.drinks.slice(0, 1000).map((d) => ({
      id: String(d.id || "").slice(0, 40),
      cat: String(d.cat || "").slice(0, 40),
      name: String(d.name || "").slice(0, 60),
      ico: String(d.ico || "").slice(0, 8),
      price: int(d.price, 0, 100_000_000) ?? 0,
      active: d.active !== false,
    })),
    device: String(c.device || "").slice(0, 40),
  };
  if (Buffer.byteLength(JSON.stringify(out)) > MAX_CATALOGUE_BYTES) throw fail(413, "too_big", "Catalogue trop volumineux.");
  return out;
}

// --- actions ---------------------------------------------------------------------------------------
const actions = {
  async ping() {
    return { ok: true };
  },

  async config_get({ store }) {
    const cfg = await readConfig(store);
    return { pinSet: !!cfg.pinHash, deviceName: cfg.deviceName || "" };
  },

  async settings_put({ store, input }) {
    const deviceName = String(input.deviceName || "").trim().slice(0, 40);
    if (!deviceName) throw fail(400, "bad_name", "Nom de caisse vide.");
    await update(store, "config", (cfg) => ({ ...(cfg || {}), deviceName }));
    return { ok: true };
  },

  async pin_check({ store, input }) {
    const hash = String(input.hash || "");
    if (!HASH.test(hash)) throw fail(400, "bad_hash", "Code invalide.");
    const cfg = await readConfig(store);
    if (!cfg.pinHash) return { ok: false, noPin: true };
    assertNotLocked(cfg);
    if (safeEqual(hash, cfg.pinHash)) {
      if (cfg.fails || cfg.lockedUntil) await update(store, "config", (c) => ({ ...(c || {}), fails: 0, lockedUntil: 0 }));
      return { ok: true };
    }
    const st = await bumpFails(store);
    if (st.locked) throw fail(429, "locked", "Trop d'essais : réessayez dans quelques minutes.", { retryAfter: Math.ceil(LOCK_MS / 1000) });
    return { ok: false, remaining: st.remaining };
  },

  async pin_set({ store, input, req }) {
    const hash = String(input.hash || "");
    if (!HASH.test(hash)) throw fail(400, "bad_hash", "Code invalide.");
    const cfg = await readConfig(store);
    if (cfg.pinHash) await requireAdmin(store, req); // changer un code existant : il faut connaître l'ancien
    await update(store, "config", (c) => ({ ...(c || {}), pinHash: hash, fails: 0, lockedUntil: 0 }));
    return { ok: true };
  },

  async catalogue_get({ store }) {
    const data = await store.get("catalogue", { type: "json" });
    return data ? { exists: true, data } : { exists: false };
  },

  async catalogue_put({ store, input, req }) {
    await requireAdmin(store, req);
    const clean = cleanCatalogue(input.catalogue);
    const wanted = int(input.catalogue && input.catalogue.ts, 0, 4_000_000_000_000) ?? Date.now();
    let ts = 0;
    await update(store, "catalogue", (cur) => {
      ts = Math.max(wanted, ((cur && cur.ts) || 0) + 1); // la version ne recule jamais, même si l'heure d'une tablette est décalée
      return { ...clean, ts };
    });
    return { ok: true, ts };
  },

  async order_add({ store, input }) {
    const order = cleanOrder(input.id, input.order);
    const key = `orders/${parisDay(order.ts)}/${slug(order.device)}`;
    await update(store, key, (cur) => {
      const list = (cur && cur.orders) || [];
      if (list.some((x) => x.id === order.id)) return undefined; // déjà reçue : on ne duplique pas
      return { orders: [...list, order] };
    });
    return { ok: true };
  },

  async orders_list({ store, input, req }) {
    await requireAdmin(store, req);
    const fromTs = int(input.from_ts, 0, 4_000_000_000_000) ?? 0;
    const limit = Math.min(int(input.limit, 1, LIST_LIMIT) ?? 1000, LIST_LIMIT);
    const { blobs } = await store.list({ prefix: "orders/" });
    const byDay = new Map();
    for (const b of blobs) {
      const [, day] = b.key.split("/");
      if (!DAY.test(day || "")) continue;
      if (!byDay.has(day)) byDay.set(day, []);
      byDay.get(day).push(b.key);
    }
    const days = [...byDay.keys()].sort();
    const fromDay = fromTs ? parisDay(fromTs) : "0000-00-00";
    const out = [];
    let bytes = 0;
    for (const day of days) {
      if (day < fromDay) continue;
      const shards = await Promise.all(byDay.get(day).map((k) => store.get(k, { type: "json" })));
      for (const s of shards) for (const o of (s && s.orders) || []) if (o.ts >= fromTs) { out.push(o); bytes += JSON.stringify(o).length; }
      if (out.length >= limit || bytes > LIST_BYTES) break; // on rend des journées entières
    }
    out.sort((a, b) => a.ts - b.ts);
    return { orders: out };
  },

  async orders_wipe({ store, req }) {
    await requireAdmin(store, req);
    const { blobs } = await store.list({ prefix: "orders/" });
    for (let i = 0; i < blobs.length; i += 8) await Promise.all(blobs.slice(i, i + 8).map((b) => store.delete(b.key)));
    return { deleted: blobs.length };
  },

  async pointage_get({ store, input, req }) {
    await requireAdmin(store, req);
    if (!DAY.test(String(input.date || ""))) throw fail(400, "bad_date", "Date invalide.");
    const data = await store.get(`pointages/${input.date}`, { type: "json" });
    return data ? { exists: true, data } : { exists: false };
  },

  async pointage_put({ store, input, req }) {
    await requireAdmin(store, req);
    if (!DAY.test(String(input.date || ""))) throw fail(400, "bad_date", "Date invalide.");
    if (!input.rec || typeof input.rec !== "object" || Buffer.byteLength(JSON.stringify(input.rec)) > MAX_POINTAGE_BYTES)
      throw fail(400, "bad_pointage", "Pointage invalide.");
    await store.setJSON(`pointages/${input.date}`, input.rec);
    return { ok: true };
  },
};

// --- point d'entrée -------------------------------------------------------------------------------
export function createHandler(getStore) {
  let storeP = null;
  return async (req) => {
    if (req.method !== "POST") return reply(405, { error: "Méthode non autorisée.", code: "method" });
    const expected = (process.env.CAISSE_TOKEN || "").trim();
    if (!expected || !safeEqual(req.headers.get("x-caisse-token") || "", expected))
      return reply(401, { error: "Code d'accès de la caisse incorrect ou non configuré.", code: "bad_token" });
    let input;
    try { input = await req.json(); } catch { return reply(400, { error: "Requête illisible.", code: "bad_json" }); }
    const action = actions[input && input.action];
    if (!action) return reply(400, { error: "Action inconnue.", code: "bad_action" });
    try {
      storeP = storeP || Promise.resolve(getStore());
      const store = await storeP;
      return reply(200, await action({ store, input, req }));
    } catch (e) {
      if (e instanceof ApiError) return reply(e.status, { error: e.message, code: e.code, ...(e.extra || {}) });
      console.error("data function error:", e);
      storeP = null; // en cas de panne passagère, on retentera une connexion propre
      return reply(500, { error: "Erreur interne de la base de données.", code: "internal" });
    }
  };
}

export default createHandler(async () => {
  const { getStore } = await import("@netlify/blobs");
  return getStore({ name: STORE_NAME, consistency: "strong" });
});
