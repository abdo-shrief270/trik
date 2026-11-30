import { createApp } from 'vue'
import App from './App.vue'
import { boot, load } from './state'
import './style.css'

boot()
createApp(App).mount('#app')
void load()
setInterval(() => {
  if (document.visibilityState === 'visible') void load()
}, 60_000)
