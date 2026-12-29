import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import path from 'node:path';

/**
 * Plugin ligero de ofuscación JS activable en empaquetado comercial (OBFUSCATE=true).
 */
function tablaswpObfuscatorPlugin() {
  const shouldObfuscate = process.env.OBFUSCATE === 'true';
  return {
    name: 'tablaswp-obfuscator',
    enforce: 'post',
    async generateBundle(_options, bundle) {
      if (!shouldObfuscate) return;
      const { default: JavaScriptObfuscator } = await import('javascript-obfuscator');
      for (const file of Object.values(bundle)) {
        if (file.type === 'chunk' && file.fileName.endsWith('.js')) {
          const result = JavaScriptObfuscator.obfuscate(file.code, {
            compact: true,
            controlFlowFlattening: true,
            controlFlowFlatteningThreshold: 0.5,
            deadCodeInjection: false,
            identifierNamesGenerator: 'hexadecimal',
            renameGlobals: false,
            selfDefending: true,
            stringArray: true,
            stringArrayEncoding: ['base64'],
            stringArrayThreshold: 0.75,
          });
          file.code = result.getObfuscatedCode();
        }
      }
    },
  };
}

export default defineConfig({
  plugins: [react(), tablaswpObfuscatorPlugin()],
  build: {
    outDir: path.resolve(__dirname, 'assets/dist'),
    emptyOutDir: true,
    sourcemap: false,
    minify: 'terser',
    terserOptions: {
      compress: {
        drop_console: true,
        drop_debugger: true,
      },
      format: {
        comments: false,
      },
    },
    rollupOptions: {
      input: {
        frontend: path.resolve(__dirname, 'assets/src/frontend.jsx'),
      },
      output: {
        entryFileNames: '[name].js',
        assetFileNames: '[name][extname]',
      },
    },
  },
});
