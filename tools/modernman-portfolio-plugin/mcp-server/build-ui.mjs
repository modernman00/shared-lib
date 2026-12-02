import esbuild from 'esbuild';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const appEntry = path.join(__dirname, 'app-src', 'app.js');
const templatePath = path.join(__dirname, 'app-src', 'template.html');
const distDir = path.join(__dirname, 'dist');
const outPath = path.join(distDir, 'dashboard.html');

const result = await esbuild.build({
  entryPoints: [appEntry],
  bundle: true,
  format: 'iife',
  platform: 'browser',
  target: ['es2020'],
  minify: true,
  write: false,
});

const bundledJs = result.outputFiles[0].text;
const template = fs.readFileSync(templatePath, 'utf8');
if (!template.includes('/*__INLINE_APP_JS__*/')) {
  throw new Error('Template placeholder /*__INLINE_APP_JS__*/ not found');
}

const finalHtml = template.replace('/*__INLINE_APP_JS__*/', () => bundledJs);
fs.mkdirSync(distDir, { recursive: true });
fs.writeFileSync(outPath, finalHtml, 'utf8');
console.log(`Built self-contained MCP App HTML: ${outPath} (${Buffer.byteLength(finalHtml, 'utf8')} bytes)`);
