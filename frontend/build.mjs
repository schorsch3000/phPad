// Bundles frontend/src into htdocs/assets/. The output is committed, so the server needs no Node.
// Usage: node frontend/build.mjs [--watch]
//
// Every file name carries a content hash, so the files can be cached "forever" (see the nginx
// /assets/ location in docs/installation.md). htdocs/assets/manifest.json tells PHP the current names of
// the entry script and stylesheet. The editor code is a separate chunk that the start page preloads.
import * as esbuild from 'esbuild';
import { rmSync, writeFileSync } from 'node:fs';
import { basename } from 'node:path';
import { randomUUID } from 'node:crypto';

const outdir = new URL('../htdocs/assets/', import.meta.url).pathname;

const manifest = {
    name: 'manifest',
    setup(build) {
        build.onStart(() => rmSync(outdir, { recursive: true, force: true }));
        build.onEnd((result) => {
            if (result.errors.length) return;
            // a new id per build: browsers see that a deploy happened and reload (see app/src/App.php).
            // PHPAD_BUILD_ID fixes it (dev/release-archive uses the commit), so a release can be rebuilt byte for byte.
            const files = { build: process.env.PHPAD_BUILD_ID || randomUUID() };
            for (const [file, meta] of Object.entries(result.metafile.outputs)) {
                if (meta.entryPoint === 'frontend/src/main.js') {
                    files.js = basename(file);
                    if (meta.cssBundle) files.css = basename(meta.cssBundle);
                }
            }
            writeFileSync(`${outdir}/manifest.json`, JSON.stringify(files, null, 2) + '\n');
        });
    },
};

const options = {
    entryPoints: ['frontend/src/main.js'],
    bundle: true,
    splitting: true,
    format: 'esm',
    target: ['es2022'],
    outdir,
    entryNames: 'app-[hash]',
    chunkNames: 'chunks/[name]-[hash]',
    assetNames: 'fonts/[name]-[hash]',
    // .woff: fallbacks for old browsers in some font CSS; .md: the Markdown guide, bundled as a string
    // .ttf: KaTeX's oldest font fallbacks
    loader: { '.woff2': 'file', '.woff': 'file', '.ttf': 'file', '.md': 'text' },
    metafile: true,
    minify: true,
    legalComments: 'none',
    logLevel: 'info',
    plugins: [manifest],
};

if (process.argv.includes('--watch')) {
    await (await esbuild.context({ ...options, minify: false, sourcemap: 'inline' })).watch();
} else {
    await esbuild.build(options);
}
