import Echo from 'laravel-echo'
import Pusher from 'pusher-js'

window.Pusher = Pusher

const rawReverbKey = import.meta.env.VITE_REVERB_APP_KEY
const reverbKey = typeof rawReverbKey === 'string' ? rawReverbKey.trim() : ''

if (reverbKey) {
  try {
    const reverbPort = Number.parseInt(import.meta.env.VITE_REVERB_PORT, 10)
    window.Echo = new Echo({
      broadcaster: 'reverb',
      key: reverbKey,
      wsHost: import.meta.env.VITE_REVERB_HOST,
      wsPort: Number.isNaN(reverbPort) ? 80 : reverbPort,
      wssPort: Number.isNaN(reverbPort) ? 443 : reverbPort,
      forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
      enabledTransports: ['ws', 'wss'],
    })
  } catch (error) {
    console.warn('[Echo] Failed to initialize Laravel Echo:', error)
    window.Echo = null
  }
} else {
  window.Echo = null
}
