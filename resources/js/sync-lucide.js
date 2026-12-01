import { copyFileSync, mkdirSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const packageDirectory = dirname(require.resolve('lucide-static/package.json'));
const destination = fileURLToPath(new URL('../fonts/lucide-generated/', import.meta.url));

mkdirSync(destination, { recursive: true });

for (const [source, name] of [
    ['font/lucide.ttf', 'lucide.ttf'],
    ['font/codepoints.json', 'codepoints.json'],
    ['LICENSE', 'LICENSE'],
]) {
    copyFileSync(join(packageDirectory, source), join(destination, name));
}
