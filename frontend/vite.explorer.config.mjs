import fs from 'node:fs';
import path from 'node:path';
import { defineConfig } from 'vite';

const outDir = path.resolve(import.meta.dirname, '../backend/webroot/js');

export default defineConfig(({ mode }) => ({
    base: './',
    plugins: [{
        name: 'caps-explorer-version-files',
        writeBundle(_, bundle) {
            const entry = Object.values(bundle).find(item => item.type === 'chunk' && item.isEntry);
            const css = Object.values(bundle).find(item => item.type === 'asset' && item.fileName.endsWith('.css'));
            if (!entry || !css) {
                throw new Error('GraphQL Explorer build is missing JS or CSS');
            }
            fs.writeFileSync(path.join(outDir, 'graphql-explorer.js.version'), entry.fileName);
            fs.writeFileSync(path.join(outDir, 'graphql-explorer.css.version'), css.fileName);
        },
    }],
    build: {
        outDir,
        emptyOutDir: false,
        sourcemap: mode !== 'production',
        minify: mode === 'production' ? 'oxc' : false,
        cssCodeSplit: false,
        rollupOptions: {
            input: path.resolve(import.meta.dirname, 'src/graphql-explorer.jsx'),
            output: {
                entryFileNames: 'graphql-explorer-[hash].js',
                assetFileNames: 'graphql-explorer-[hash][extname]',
                chunkFileNames: 'graphql-explorer-chunk-[hash].js',
                format: 'es',
            },
        },
    },
}));
