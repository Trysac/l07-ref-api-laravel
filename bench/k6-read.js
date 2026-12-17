// Docker phase D4: Octane (FrankenPHP) vs PHP-FPM + nginx, same profile as L04's bench/k6-read.js.
// Constant arrival rate per run; the summary gives p50/p95/p99, so the highest rate with
// p99 < 250 ms can be read off. One owner token hits the per-user quota (120/min), so most
// answers are 429: every request still takes the snapshot lock on MySQL (ADR 0006/0008), which is
// the path being measured; 200 and 429 are both expected.
//   docker run --rm -i --network l07-aforo_aforo -e BASE=http://api:8080 -e RATE=100 -e TOKEN -e ORG \
//     grafana/k6:1.8.3@sha256:2cd9cd09e4119340a122aaf06f30cf3009c19db23b87954909fba0d3eda58e08 run - < bench/k6-read.js
import http from "k6/http";
import { check } from "k6";

const RATE = Number(__ENV.RATE || 100);
const BASE = __ENV.BASE || "http://api:8080";
const PARAMS = {
  headers: { Authorization: `Bearer ${__ENV.TOKEN}` },
  responseCallback: http.expectedStatuses(200, 429),
};

export const options = {
  scenarios: {
    read: { executor: "constant-arrival-rate", rate: RATE, timeUnit: "1s", duration: __ENV.DURATION || "20s",
            preAllocatedVUs: 50, maxVUs: 400 },
  },
  summaryTrendStats: ["med", "p(95)", "p(99)", "max"],
};

export default function () {
  const r = http.get(`${BASE}/api/v1/orgs/${__ENV.ORG}/events`, PARAMS);
  check(r, { "200 or 429": (res) => res.status === 200 || res.status === 429 });
}
