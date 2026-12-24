// Vietnam is UTC+07:00 on both boundaries. Never use the browser's local midnight.
export const christmasStart = Date.parse("2026-12-24T00:00:00+07:00");
export const christmasEnd = Date.parse("2026-12-26T00:00:00+07:00");

export const isChristmasActive = (now = Date.now()) =>
  now >= christmasStart && now < christmasEnd;

type UserId = string | number;
const keyFor = (id: UserId) => "kps.christmas.2026." + id;
const memory = new Map<string, string>();

// Browser storage is optional. If writes are blocked, keep the marker in this
// tab instead of failing sign-in or reopening on every client-side navigation.
function load(key: string) {
  if (memory.has(key)) return memory.get(key);
  try {
    return window.localStorage.getItem(key);
  } catch {
    return null;
  }
}

function save(key: string, value: string) {
  try {
    window.localStorage.setItem(key, value);
    memory.delete(key);
  } catch {
    memory.set(key, value);
  }
}

// This identifies only the greeting cycle. No auth tokens or personal details.
const ticket = () =>
  Date.now().toString(36) + Math.random().toString(36).slice(2);

export function startChristmasSession(id: UserId) {
  if (isChristmasActive()) save(keyFor(id), ticket() + ":new");
}

export function endChristmasSession(id: UserId) {
  // A tombstone also disarms tabs that opened before the first marker existed.
  if (isChristmasActive()) save(keyFor(id), "closed");
}

export function christmasSession(id: UserId) {
  const key = keyFor(id);
  // Already authenticated when the campaign started: all tabs use the same cycle.
  const current = () => load(key) || "existing:new";
  const cycle = current().split(":")[0] + ":";
  const status = () => {
    const value = current();
    if (!value.startsWith(cycle)) return "expired";
    const state = value.slice(cycle.length).split(":")[0];
    if (state === "new" || state === "shown" || state === "read") return state;
    return "expired";
  };

  function open() {
    const state = status();
    if (!isChristmasActive() || state === "expired") return false;
    if (state === "new") save(key, cycle + "shown");
    return true;
  }

  function markRead() {
    if (isChristmasActive() && status() !== "expired")
      save(key, cycle + "read");
  }

  async function claim(ready: () => boolean) {
    const canShow = () => ready() && isChristmasActive() && status() === "new";
    try {
      if (navigator.locks) {
        return await navigator.locks.request(key, () => canShow() && open());
      }
    } catch {
      // Some embedded browsers expose Web Locks but reject access.
    }
    if (!canShow()) return false;
    // With no lock service, verify our marker after concurrent tabs settle.
    const marker = cycle + "shown:" + ticket();
    save(key, marker);
    await new Promise((resolve) => setTimeout(resolve, 60));
    return ready() && isChristmasActive() && current() === marker;
  }

  return { key, status, open, markRead, claim };
}
