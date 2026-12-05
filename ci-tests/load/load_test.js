import http from 'k6/http';
import { check, sleep } from 'k6';

const BASE = __ENV.SEMMOZHI_API_URL || 'http://127.0.0.1:8080/api';

export const options = {
  scenarios: {
    destinations_10vu: {
      executor: 'constant-vus',
      vus: 10,
      duration: '10s',
      exec: 'destinationsFlow',
      tags: { load_id: 'LOAD-023' },
    },
    query_10vu: {
      executor: 'constant-vus',
      vus: 10,
      duration: '10s',
      startTime: '11s',
      exec: 'queryFlow',
      tags: { load_id: 'LOAD-095' },
    },
    routes_25vu: {
      executor: 'constant-vus',
      vus: 25,
      duration: '10s',
      startTime: '22s',
      exec: 'routesFlow',
      tags: { load_id: 'LOAD-115' },
    },
    nearby_25vu: {
      executor: 'constant-vus',
      vus: 25,
      duration: '10s',
      startTime: '33s',
      exec: 'nearbyFlow',
      tags: { load_id: 'LOAD-133' },
    },
    login_10vu: {
      executor: 'constant-vus',
      vus: 10,
      duration: '10s',
      startTime: '44s',
      exec: 'loginFlow',
      tags: { load_id: 'LOAD-005' },
    },
    tips_50vu: {
      executor: 'constant-vus',
      vus: 50,
      duration: '10s',
      startTime: '55s',
      exec: 'tipsAndPhrasesFlow',
      tags: { load_id: 'LOAD-063' },
    },
  },
  thresholds: {
    http_req_failed: ['rate<0.05'],
  },
};

export function destinationsFlow() {
  const res = http.get(`${BASE}/destinations.php?city=Chennai`);
  check(res, { 'destinations 200': (r) => r.status === 200 });
  sleep(0.1);
}

export function queryFlow() {
  const res = http.post(
    `${BASE}/query.php`,
    JSON.stringify({ question: 'I have 9 hours to board the flight in chennai I am in MGR central what are the place I can visite' }),
    { headers: { 'Content-Type': 'application/json' } }
  );
  check(res, { 'query 200': (r) => r.status === 200 });
  sleep(0.2);
}

export function routesFlow() {
  const res = http.get(`${BASE}/transport-routes.php?origin=Central&destination=Marina`);
  check(res, { 'routes 200': (r) => r.status === 200 });
  sleep(0.1);
}

export function nearbyFlow() {
  const res = http.get(`${BASE}/destinations-nearby.php?lat=13.0827&lon=80.2707`);
  check(res, { 'nearby 200': (r) => r.status === 200 });
  sleep(0.1);
}

export function loginFlow() {
  const res = http.post(
    `${BASE}/login.php`,
    JSON.stringify({ email: 'ci.tester@semmozhi.test', password: 'password' }),
    { headers: { 'Content-Type': 'application/json' } }
  );
  check(res, { 'login 200': (r) => r.status === 200 });
  sleep(0.2);
}

export function tipsAndPhrasesFlow() {
  const r1 = http.get(`${BASE}/travel-tips.php`);
  const r2 = http.get(`${BASE}/useful-phrases.php`);
  check(r1, { 'tips 200': (r) => r.status === 200 });
  check(r2, { 'phrases 200': (r) => r.status === 200 });
  sleep(0.1);
}

export function handleSummary(data) {
  return {
    'ci-tests/reports/load/k6-summary.json': JSON.stringify(data, null, 2),
  };
}
