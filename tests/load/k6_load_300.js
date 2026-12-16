import http from 'k6/http';
import { check, sleep } from 'k6';

const BASE_URL = __ENV.BASE_URL || 'http://127.0.0.1:18094/tourcompanion/api';
const MODE = __ENV.LOAD_MODE || 'smoke'; // 'smoke' (push/PR) | 'heavy' (workflow_dispatch)

export const options = MODE === 'heavy'
  ? {
      stages: [
        { duration: '10s', target: 10 },
        { duration: '15s', target: 25 },
        { duration: '15s', target: 50 },
        { duration: '15s', target: 100 },
        { duration: '10s', target: 0 },
      ],
      thresholds: {
        http_req_failed: ['rate<0.05'],
        http_req_duration: ['p(95)<4000'],
      },
    }
  : {
      stages: [
        { duration: '5s', target: 1 },
        { duration: '8s', target: 5 },
        { duration: '8s', target: 10 },
        { duration: '4s', target: 0 },
      ],
      thresholds: {
        http_req_failed: ['rate<0.02'],
        http_req_duration: ['p(95)<2500'],
      },
    };

const queryPayloads = [
  JSON.stringify({ question: 'Tell me about Marina Beach' }),
  JSON.stringify({ question: 'How do I go to Kapaleeshwarar Temple from Guindy?' }),
  JSON.stringify({ question: 'Timings for bus 5C from Taramani' }),
  JSON.stringify({ question: 'Nearest metro station to Marina Beach' }),
  JSON.stringify({ question: 'Which malls are near Marina Beach?' }),
  JSON.stringify({ question: 'Emergency helpline in Chennai' }),
];

export default function () {
  const h = http.get(`${BASE_URL}/health.php`);
  check(h, { 'health 200': (r) => r.status === 200 });

  const d = http.get(`${BASE_URL}/destinations.php`);
  check(d, { 'destinations 200': (r) => r.status === 200 });

  const qPayload = queryPayloads[Math.floor(Math.random() * queryPayloads.length)];
  const q = http.post(`${BASE_URL}/query.php`, qPayload, {
    headers: { 'Content-Type': 'application/json' },
  });
  check(q, { 'query 200': (r) => r.status === 200 });

  const nb = http.get(`${BASE_URL}/destinations-nearby.php?lat=13.05&lon=80.28`);
  check(nb, { 'nearby 200': (r) => r.status === 200 });

  const tr = http.get(`${BASE_URL}/transport-routes.php?origin=Guindy&destination=Marina+Beach`);
  check(tr, { 'routes <500': (r) => r.status < 500 });

  sleep(0.2);
}

export function handleSummary(data) {
  return {
    'tests/load/results/k6-summary.json': JSON.stringify(data, null, 2),
  };
}
