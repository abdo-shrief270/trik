import { createApp } from 'vue'
import App from './App.vue'
import { boot, keepFresh, load } from './state'
// the shared tokens first (vite.config.ts turns their dark theme into "follow the device"), then the page's own CSS
import '../../../../packages/design-tokens/tokens.css'
import './style.css'

boot()
createApp(App).mount('#app')
void load()
keepFresh()
