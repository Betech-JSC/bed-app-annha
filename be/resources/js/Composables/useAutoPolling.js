import { ref, computed, onMounted, onUnmounted } from 'vue'

/**
 * Auto-polling composable (mặc định 30 giây).
 * - Tự động tạm dừng khi tab trình duyệt bị ẩn (document.hidden).
 * - Tự động làm mới & chạy lại khi quay lại tab.
 * - Dọn dẹp hoàn toàn timer & listener trong onUnmounted (an toàn SSR).
 */
export function useAutoPolling(callback, options = {}) {
  const intervalMs = options.intervalMs ?? 30000
  const immediate = options.immediate ?? false

  const isPolling = ref(false)
  const isPaused = ref(false)
  const lastUpdated = ref(new Date())
  const error = ref(null)

  let timerId = null
  let hiddenAt = null
  let disposed = false

  const lastUpdatedText = computed(() => {
    if (!lastUpdated.value) return '—'
    const d = lastUpdated.value
    const hh = String(d.getHours()).padStart(2, '0')
    const mm = String(d.getMinutes()).padStart(2, '0')
    const ss = String(d.getSeconds()).padStart(2, '0')
    return `${hh}:${mm}:${ss}`
  })

  const clearTimer = () => {
    if (timerId !== null) {
      clearInterval(timerId)
      timerId = null
    }
  }

  const execute = async () => {
    if (disposed || isPolling.value) return
    if (typeof document !== 'undefined' && document.hidden) return

    isPolling.value = true
    error.value = null
    try {
      await callback()
      if (!disposed) {
        lastUpdated.value = new Date()
      }
    } catch (e) {
      if (!disposed) {
        error.value = e
      }
    } finally {
      if (!disposed) {
        isPolling.value = false
      }
    }
  }

  const startTimer = () => {
    clearTimer()
    if (disposed || isPaused.value) return
    if (typeof window === 'undefined') return
    timerId = window.setInterval(() => {
      execute()
    }, intervalMs)
  }

  const refreshNow = async () => {
    await execute()
    if (!isPaused.value) {
      startTimer()
    }
  }

  const pause = () => {
    isPaused.value = true
    clearTimer()
  }

  const resume = () => {
    isPaused.value = false
    startTimer()
  }

  const handleVisibilityChange = () => {
    if (typeof document === 'undefined') return
    if (document.hidden) {
      hiddenAt = Date.now()
      clearTimer()
    } else {
      const elapsed = hiddenAt ? Date.now() - hiddenAt : 0
      hiddenAt = null
      if (!isPaused.value) {
        if (elapsed >= intervalMs) {
          refreshNow()
        } else {
          startTimer()
        }
      }
    }
  }

  onMounted(() => {
    if (typeof document !== 'undefined') {
      document.addEventListener('visibilitychange', handleVisibilityChange)
    }
    if (immediate) {
      execute()
    }
    startTimer()
  })

  onUnmounted(() => {
    disposed = true
    clearTimer()
    if (typeof document !== 'undefined') {
      document.removeEventListener('visibilitychange', handleVisibilityChange)
    }
  })

  return {
    lastUpdated,
    lastUpdatedText,
    isPolling,
    isPaused,
    error,
    refreshNow,
    pause,
    resume,
  }
}
