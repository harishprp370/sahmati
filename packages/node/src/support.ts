import { randomBytes } from 'node:crypto';

/** The app's own person record, referenced and never copied (spec: "Principal reference"). */
export interface PrincipalRef {
  type: string;
  id: string;
}

/** Anything that identifies a person: a ref, or an object with `id` (type defaults to "user"). */
export type PrincipalLike = PrincipalRef | { id: string | number; type?: string };

export function principalRef(p: PrincipalLike, defaultType = 'user'): PrincipalRef {
  const type = String(p.type ?? defaultType);
  // A missing id would become "undefined" and an empty one would match too much: refuse both.
  if (p.id === null || p.id === undefined || String(p.id).trim() === '' || type.trim() === '') {
    throw new TypeError('A principal needs a type and an id (an unsaved user has no id yet).');
  }
  return { type, id: String(p.id) };
}

export function principalColumns(ref: PrincipalRef) {
  return { principal_type: ref.type, principal_id: ref.id };
}

/** Injectable clock, so jobs and tests can control time. */
export interface Clock {
  now(): Date;
}

export const systemClock: Clock = { now: () => new Date() };

/** ISO 8601 UTC, ms precision: "2027-06-01T10:00:00.000Z". Sorts correctly as text. */
export function iso(date: Date): string {
  return date.toISOString();
}

/**
 * Dates as the spec and the Laravel package write them: ISO 8601 UTC to the second
 * (`2026-01-02T03:04:05Z`). Milliseconds are kept in the database, for ordering, but never
 * shown, so a fixed test clock and a production clock give the same format (review 2.26).
 */
export function isoOut(value: string | null | undefined): string | null {
  if (!value) return null;
  return value.replace(/\.\d+Z$/, 'Z');
}

export function addHours(date: Date, hours: number): Date {
  return new Date(date.getTime() + hours * 3_600_000);
}

export function addDays(date: Date, days: number): Date {
  return addHours(date, days * 24);
}

const ENCODING = '0123456789abcdefghjkmnpqrstvwxyz'; // Crockford base32, lower case
let lastTime = -1;
let lastRandom: number[] = [];

/**
 * Monotonic ULID: ids made in the same millisecond still sort in creation order,
 * which keeps "latest record wins" correct for fast grant/withdraw pairs.
 */
export function ulid(now: number = Date.now()): string {
  if (now <= lastTime) {
    now = lastTime;
    let i = lastRandom.length - 1;
    while (i >= 0 && lastRandom[i] === 31) lastRandom[i--] = 0;
    if (i >= 0) lastRandom[i]! += 1;
  } else {
    lastTime = now;
    const bytes = randomBytes(16);
    lastRandom = Array.from({ length: 16 }, (_, k) => bytes[k]! % 32);
  }
  let time = '';
  let t = now;
  for (let i = 0; i < 10; i++) {
    time = ENCODING[t % 32] + time;
    t = Math.floor(t / 32);
  }
  return time + lastRandom.map((n) => ENCODING[n]).join('');
}

export function json(value: unknown): string | null {
  return value === undefined || value === null ? null : JSON.stringify(value);
}

export function parseJson<T>(value: string | null | undefined, fallback: T): T {
  if (value === null || value === undefined || value === '') return fallback;
  return JSON.parse(value) as T;
}
