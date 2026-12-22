import path from 'node:path';
import type { NextConfig } from 'next';

const repoRoot = path.join(import.meta.dirname, '../..');

const config: NextConfig = {
  // The @sahmati packages are linked from ../../packages, outside this folder.
  turbopack: { root: repoRoot },
  outputFileTracingRoot: repoRoot,
  // Server-only packages: load from node_modules at runtime instead of bundling.
  serverExternalPackages: ['@sahmati/node', '@sahmati/next', 'kysely'],
};

export default config;
