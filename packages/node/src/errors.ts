export const ErrorCode = {
  NO_PUBLISHED_NOTICE: 'NO_PUBLISHED_NOTICE',
  NOTICE_INCOMPLETE: 'NOTICE_INCOMPLETE',
  NOT_CONSENT_BASED: 'NOT_CONSENT_BASED',
  CHILD_NEEDS_GUARDIAN: 'CHILD_NEEDS_GUARDIAN',
  CHILD_BLOCKED_PURPOSE: 'CHILD_BLOCKED_PURPOSE',
  REJECT_NEEDS_REASON: 'REJECT_NEEDS_REASON',
  INVALID_CONFIG: 'INVALID_CONFIG',
  NOTIFICATION_INCOMPLETE: 'NOTIFICATION_INCOMPLETE',
  REQUEST_CLOSED: 'REQUEST_CLOSED',
  UNKNOWN_PURPOSE: 'UNKNOWN_PURPOSE',
  NOT_FOUND: 'NOT_FOUND',
  NO_ERASURE_SOURCE: 'NO_ERASURE_SOURCE',
  TOO_MANY_OPEN_REQUESTS: 'TOO_MANY_OPEN_REQUESTS',
  BREACH_STATE: 'BREACH_STATE',
  ERASURE_STARTED: 'ERASURE_STARTED',
} as const;

export type ErrorCode = (typeof ErrorCode)[keyof typeof ErrorCode];

/** Every Sahmati error carries a spec error code. */
export class SahmatiError extends Error {
  constructor(
    public readonly code: ErrorCode,
    message: string,
  ) {
    super(message);
    this.name = 'SahmatiError';
  }
}
