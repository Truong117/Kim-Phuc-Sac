// Boundaries use Vietnam time regardless of the device time zone. End is exclusive.
export const christmas = {
  name: "christmas",
  start: Date.parse("2026-12-24T00:00:00+07:00"),
  end: Date.parse("2026-12-26T00:00:00+07:00"),
  prefix: "kps.christmas.2026.",
} as const;
export const newYear = {
  name: "newYear",
  start: Date.parse("2026-12-31T07:00:00+07:00"),
  end: Date.parse("2027-01-06T00:00:00+07:00"),
  prefix: "kps.newyear.2027.",
} as const;

const campaigns = [christmas, newYear];
type Campaign = (typeof campaigns)[number];
export const activeCampaign = (now = Date.now()) =>
  campaigns.find(({ start, end }) => now >= start && now < end);

export function nextBoundary(now = Date.now()) {
  const next = campaigns.find(({ end }) => now < end);
  return next && (now < next.start ? next.start : next.end);
}

type UserId = string | number;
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

// The first digit is this login's card. The rest are unused cards in the
// current shuffled batch. A new batch never starts with the previous card.
const indices = "0123456";
function draw(previous: string) {
  let pool = previous.slice(1);
  if (!pool) pool = indices;
  const candidates = pool === indices ? pool.replace(previous[0] ?? "", "") : pool;
  const selected = candidates[Math.floor(Math.random() * candidates.length)];
  return selected + pool.replace(selected, "");
}

function order(key: string) {
  const saved = load(key)?.split(":")[2] ?? "";
  return /^[0-6]{1,7}$/.test(saved) && new Set(saved).size === saved.length
    ? saved : "";
}

export function startGreetingSession(id: UserId) {
  const campaign = activeCampaign();
  if (!campaign) return;
  const key = campaign.prefix + id;
  const queue = campaign === newYear ? draw(order(key)) : "";
  save(key, ticket() + ":new:" + queue);
}

export function endGreetingSession(id: UserId) {
  const campaign = activeCampaign();
  if (!campaign) return;
  const key = campaign.prefix + id;
  save(key, "closed:expired:" + order(key));
}

export function greetingSession(id: UserId, campaign: Campaign) {
  const key = campaign.prefix + id;
  const isActive = () => activeCampaign() === campaign;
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

  // For users already signed in at launch, choose on claim under the tab lock.
  const queue = () => campaign === newYear ? order(key) || draw("") : "";
  const index = () => Number(order(key)[0] ?? 0);

  function open() {
    const state = status();
    if (!isActive() || state === "expired") return false;
    if (state === "new") save(key, cycle + "shown:" + queue());
    return true;
  }

  function markRead() {
    if (isActive() && status() !== "expired")
      save(key, cycle + "read:" + queue());
  }

  async function claim(ready: () => boolean) {
    const canShow = () => ready() && isActive() && status() === "new";
    try {
      if (navigator.locks) {
        return await navigator.locks.request(key, () => canShow() && open());
      }
    } catch {
      // Some embedded browsers expose Web Locks but reject access.
    }
    if (!canShow()) return false;
    // With no lock service, verify our marker after concurrent tabs settle.
    const marker = cycle + "shown:" + queue() + ":" + ticket();
    save(key, marker);
    await new Promise((resolve) => setTimeout(resolve, 60));
    return ready() && isActive() && current() === marker;
  }

  return { key, status, index, open, markRead, claim };
}
