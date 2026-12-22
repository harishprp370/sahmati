import { createCipheriv, createDecipheriv, createHash, hkdfSync, randomBytes } from 'node:crypto';

const V1 = 'enc:v1:';
const V2 = 'enc:v2:';

/** A secret: a string (any length; use 32 random bytes, e.g. `openssl rand -base64 32`) or raw bytes. */
export type EncryptionKey = string | Uint8Array;

interface Key {
  id: string;
  aes: Buffer;      // HKDF-SHA256 of the secret, for enc:v2
  legacy: Buffer;   // sha256(secret), only to read enc:v1 values written before key ids
}

function derive(secret: EncryptionKey): Key {
  const ikm = typeof secret === 'string' ? Buffer.from(secret, 'utf8') : Buffer.from(secret);
  if (ikm.length === 0) throw new TypeError('An encryption key cannot be empty.');
  const hkdf = (info: string, length: number) => Buffer.from(hkdfSync('sha256', ikm, 'sahmati', info, length));
  return {
    aes: hkdf('sahmati/aes-256-gcm', 32),
    id: hkdf('sahmati/key-id', 6).toString('hex'),   // names the key without revealing it
    legacy: createHash('sha256').update(ikm).digest(),
  };
}

/** The stored value could not be decrypted with any configured key. */
export class UndecryptableError extends Error {
  constructor(reason: string) {
    super(`Cannot decrypt stored data: ${reason}.`);
    this.name = 'UndecryptableError';
  }
}

/**
 * AES-256-GCM for personal data Sahmati stores (access exports). Writes `enc:v2:<key id>:...`
 * with the current key; reads values written with the current key, any previous key, and the
 * key-id-less `enc:v1:` format.
 */
export class Cipher {
  private readonly current: Key;
  private readonly keys: Key[];

  constructor(secret: EncryptionKey, previous: EncryptionKey[] = []) {
    this.current = derive(secret);
    this.keys = [this.current, ...previous.map(derive)];
  }

  static isEncrypted(value: string): boolean {
    return value.startsWith(V1) || value.startsWith(V2);
  }

  encrypt(plain: string): string {
    const iv = randomBytes(12);
    const c = createCipheriv('aes-256-gcm', this.current.aes, iv);
    const body = Buffer.concat([c.update(plain, 'utf8'), c.final()]);
    return `${V2}${this.current.id}:${Buffer.concat([iv, c.getAuthTag(), body]).toString('base64')}`;
  }

  /** Plain values pass through. Throws UndecryptableError if no configured key fits. */
  decrypt(value: string): string {
    if (value.startsWith(V2)) {
      const sep = value.indexOf(':', V2.length);
      const key = this.keys.find((k) => k.id === value.slice(V2.length, sep));
      if (sep < 0 || !key) throw new UndecryptableError('written with a key that is not configured');
      return open(key.aes, value.slice(sep + 1));
    }
    if (value.startsWith(V1)) {
      for (const key of this.keys) {
        try {
          return open(key.legacy, value.slice(V1.length));
        } catch {
          // try the next key
        }
      }
      throw new UndecryptableError('no configured key fits this enc:v1 value');
    }
    return value;
  }

  /** Whether `decrypt` can be expected to work, without decrypting (v1 values are only tried). */
  canDecrypt(value: string): boolean {
    if (value.startsWith(V2)) {
      const sep = value.indexOf(':', V2.length);
      return sep > 0 && this.keys.some((k) => k.id === value.slice(V2.length, sep));
    }
    return true;
  }

  /** Written with the current key in the current format. */
  isCurrent(value: string): boolean {
    return value.startsWith(`${V2}${this.current.id}:`);
  }
}

function open(key: Buffer, data: string): string {
  try {
    const raw = Buffer.from(data, 'base64');
    if (raw.length < 28) throw new Error('too short');   // 12-byte IV + 16-byte tag
    // A fixed 16-byte tag: without authTagLength Node accepts tags as short as 4 bytes.
    const d = createDecipheriv('aes-256-gcm', key, raw.subarray(0, 12), { authTagLength: 16 });
    d.setAuthTag(raw.subarray(12, 28));
    return Buffer.concat([d.update(raw.subarray(28)), d.final()]).toString('utf8');
  } catch {
    throw new UndecryptableError('the key does not fit or the value is damaged');
  }
}
