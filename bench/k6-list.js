// Wave 3: event list with seat counts (GET /orgs/{orgId}/events, 20 events per page), test mode.
// Setup resets the state, creates EVENTS published events with bookings on each and USERS members
// (each has its own 120/min quota, so the answers are 200, not 429). Measures the list path that
// ADR 0009 served with one bookings query per listed event.
//   docker run --rm --network l07-aforo_aforo -e BASE=http://api:8080 -e RATE=50 -v "$AFORO_SPEC_DIR:/spec:ro" \
//     -v "$PWD/bench:/bench:ro" grafana/k6:1.8.3@sha256:2cd9cd09e4119340a122aaf06f30cf3009c19db23b87954909fba0d3eda58e08 run /bench/k6-list.js
import http from "k6/http";
import { check, fail } from "k6";
import exec from "k6/execution";

const RATE = Number(__ENV.RATE || 50);
const BASE = __ENV.BASE || "http://api:8080";
const EVENTS = Number(__ENV.EVENTS || 20);
const USERS = Number(__ENV.USERS || 120);
const SEED = JSON.parse(open("/spec/contract/seed/seed-v1.json")); // the spec repo mounted at /spec
const ORG = SEED.fixtures.orgs.northwind;
const VENUE = SEED.fixtures.venues["nw-hall"];
const OWNER = { email: SEED.fixtures.users.ava.email, password: SEED.defaults.password };

export const options = {
  setupTimeout: "180s",
  scenarios: {
    list: { executor: "constant-arrival-rate", rate: RATE, timeUnit: "1s", duration: __ENV.DURATION || "20s",
            preAllocatedVUs: 50, maxVUs: 400 },
  },
  summaryTrendStats: ["med", "p(95)", "p(99)", "max"],
};

function json(res) {
  try { return res.json(); } catch (_) { return {}; }
}

export function setup() {
  if (http.post(`${BASE}/__test__/reset`).status !== 204) fail("reset failed");
  const owner = json(http.post(`${BASE}/api/v1/auth/login`, JSON.stringify(OWNER),
    { headers: { "Content-Type": "application/json" } })).accessToken;
  if (!owner) fail("owner login failed");
  const auth = { headers: { "Content-Type": "application/json", Authorization: `Bearer ${owner}` } };
  const events = [];
  for (let i = 0; i < EVENTS; i++) {
    const day = String(1 + i).padStart(2, "0");
    const e = json(http.post(`${BASE}/api/v1/orgs/${ORG}/events`, JSON.stringify({
      venueId: VENUE, title: `bench ${i}`, start: `2027-05-${day}T15:00:00Z`, end: `2027-05-${day}T17:00:00Z`,
      capacity: 50, waitlistEnabled: true,
    }), auth));
    if (!e.id) fail(`event ${i} not created`);
    http.post(`${BASE}/api/v1/orgs/${ORG}/events/${e.id}/publish`, null, auth);
    events.push(e.id);
  }
  const users = json(http.post(`${BASE}/__test__/users`, JSON.stringify({ orgId: ORG, count: USERS, emailPrefix: "k6list" }),
    { headers: { "Content-Type": "application/json" } })).users;
  if (!users) fail("users not created");
  users.forEach((u, i) => {
    http.post(`${BASE}/api/v1/orgs/${ORG}/events/${events[i % EVENTS]}/bookings`, JSON.stringify({ seats: 1 }), {
      headers: { "Content-Type": "application/json", Authorization: `Bearer ${u.accessToken}`, "Idempotency-Key": crypto.randomUUID() },
    });
  });
  return { tokens: users.map((u) => u.accessToken), expected: Math.min(EVENTS, 20) };
}

export default function (data) {
  const token = data.tokens[exec.scenario.iterationInTest % data.tokens.length];
  const r = http.get(`${BASE}/api/v1/orgs/${ORG}/events`, { headers: { Authorization: `Bearer ${token}` } });
  check(r, {
    "200": (res) => res.status === 200,
    "full page with counts": (res) => res.status === 200 && json(res).data.length >= data.expected
      && json(res).data.every((e) => typeof e.seatsTaken === "number"),
  });
}
