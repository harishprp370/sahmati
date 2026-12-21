import { defineConfig } from 'tsup';

export default defineConfig([
  {
    entry: ['src/index.ts', 'src/register.ts', 'src/react.ts'],
    format: ['esm', 'cjs'],
    sourcemap: true,
    clean: true,
    target: 'es2022',
    external: ['react'],
  },
  {
    // <script src=".../sahmati-widgets.js"> for sites without a bundler. Registers the elements.
    entry: { 'sahmati-widgets': 'src/register.ts' },
    format: ['iife'],
    globalName: 'Sahmati',
    minify: true,
    target: 'es2020',
    outExtension: () => ({ js: '.js' }),
  },
]);
