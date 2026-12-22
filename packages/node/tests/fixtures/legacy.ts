import { createCipheriv, createHash, randomBytes } from 'node:crypto';

/** The enc:v1 format 0.1.0 wrote: sha256(secret) as the key, no key id. */
export function encryptV1(secret: string, plain: string): string {
  const iv = randomBytes(12);
  const c = createCipheriv('aes-256-gcm', createHash('sha256').update(secret).digest(), iv);
  const body = Buffer.concat([c.update(plain, 'utf8'), c.final()]);
  return 'enc:v1:' + Buffer.concat([iv, c.getAuthTag(), body]).toString('base64');
}
