import { fileURLToPath, URL } from 'node:url'
import Vue from '@vitejs/plugin-vue'
import Fonts from 'unplugin-fonts/vite'
import { defineConfig } from 'vite'
import Vuetify, { transformAssetUrls } from 'vite-plugin-vuetify'

// https://vitejs.dev/config/
export default defineConfig({
  plugins: [
    Vue({
      template: { transformAssetUrls },
    }),
    // https://github.com/vuetifyjs/vuetify-loader/tree/master/packages/vite-plugin#readme
    Vuetify({
      autoImport: true,
      styles: {
        configFile: 'src/styles/settings.scss',
      },
    }),
    Fonts({
      fontsource: {
        families: [
          {
            name: 'Roboto',
            weights: [100, 300, 400, 500, 700, 900],
            styles: ['normal', 'italic'],
          },
        ],
      },
    }),
  ],
  define: { 'process.env': {} },
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('src', import.meta.url)),
    },
    extensions: [
      '.js',
      '.json',
      '.jsx',
      '.mjs',
      '.ts',
      '.tsx',
      '.vue',
    ],
  },
  server: {
    port: 3000,
  },
  // Unit test murni (utils/, stores/) — BUKAN test komponen Vuetify penuh
  // (butuh mount plugin Vuetify/i18n/router/pinia lengkap, di luar cakupan
  // pass pertama ini). jsdom dibutuhkan karena beberapa util (mis.
  // plugins/i18n.js) memanggil localStorage saat modul di-import.
  // globals TIDAK diaktifkan (describe/it/expect diimpor eksplisit dari
  // 'vitest' di tiap file test) — supaya tidak perlu sentuh eslint.config.js
  // untuk menambah env globals baru yang di luar cakupan pass ini.
  test: {
    environment: 'jsdom',
  },
})
