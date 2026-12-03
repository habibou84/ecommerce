// Diagnostic TEMPORAIRE : trouver l'élément qui dépasse à droite de l'écran (les fenêtres s'ouvrent alors trop larges,
// croix de fermeture hors de l'écran). Ne fait rien sauf avec « ?debug-largeur » dans l'adresse (gardé pour l'onglet ;
// « ?debug-largeur=0 » l'arrête). À retirer une fois la cause corrigée.
import { KEY } from './widthDebugFlag'

function describe(el) {
  const cls = String(el.className?.baseVal ?? el.className ?? '').trim().split(/\s+/).slice(0, 6).join('.')
  const id = el.id ? `#${el.id}` : ''
  const text = (el.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 50)
  return `${el.tagName.toLowerCase()}${id}${cls ? '.' + cls : ''}${text ? ` « ${text} »` : ''}`
}

// Fixé (ou dans un parent fixé), ou rogné par un parent qui ne laisse pas déborder : ne peut pas élargir la page
function cannotWidenPage(el) {
  for (let a = el; a && a !== document.documentElement; a = a.parentElement) {
    const s = getComputedStyle(a)
    if (s.position === 'fixed') return true
    if (a !== el && a !== document.body && s.overflowX !== 'visible') return true
  }
  return false
}

function scan(screenWidth) {
  const found = []
  for (const el of document.body.querySelectorAll('*')) {
    if (el.closest('[data-width-debug]')) continue
    const r = el.getBoundingClientRect()
    if (!r.width || r.right <= screenWidth + 1) continue
    if (cannotWidenPage(el)) continue
    found.push({ el, right: Math.round(r.right), width: Math.round(r.width) })
  }
  // Les plus « extérieurs » d'abord : un enfant d'un élément déjà listé n'apprend rien de plus
  const outer = found.filter((f) => !found.some((g) => g !== f && g.el.contains(f.el) && g.right >= f.right))
  return outer.sort((a, b) => b.right - a.right).slice(0, 8)
}

export function startWidthDebug() {
  const box = document.createElement('div')
  box.setAttribute('data-width-debug', '')
  box.style.cssText = 'position:fixed;left:0;top:0;z-index:2147483647;overflow:auto;background:rgba(15,23,42,.94);color:#fff;font:12px/1.35 monospace;padding:8px 10px;white-space:pre-wrap;word-break:break-all;box-sizing:border-box'
  const close = document.createElement('button')
  close.type = 'button'
  close.textContent = '× fermer'
  close.style.cssText = 'float:right;background:#fff;color:#0f172a;border-radius:6px;padding:2px 8px;font:12px sans-serif;margin-left:8px'
  close.onclick = () => {
    try {
      sessionStorage.removeItem(KEY)
    } catch {
      // rien à garder
    }
    clearInterval(timer)
    box.remove()
  }
  const out = document.createElement('div')
  box.append(close, out)
  document.body.appendChild(box)

  const tick = () => {
    const vv = window.visualViewport
    // Largeur réellement visible : la plus petite entre la vue et l'écran du téléphone
    const screenWidth = Math.round(Math.min(vv?.width ?? Infinity, window.screen.width || Infinity, window.innerWidth))
    // Calé sur la partie visible de l'écran (la page élargie dépasse en bas et à droite)
    box.style.width = `${screenWidth}px`
    box.style.maxHeight = `${Math.round((vv?.height ?? window.innerHeight) * 0.45)}px`
    box.style.transform = `translate(${Math.round(vv?.offsetLeft ?? 0)}px, ${Math.round(vv?.offsetTop ?? 0)}px)`
    const lines = [
      `DIAGNOSTIC LARGEUR — ${window.location.pathname}`,
      `écran visible ${screenWidth} px · page ${window.innerWidth} px · contenu ${document.documentElement.scrollWidth} px · zoom ${vv ? vv.scale.toFixed(2) : '?'}`,
    ]
    const culprits = scan(screenWidth)
    if (!culprits.length) lines.push('Rien ne dépasse à droite.')
    else {
      lines.push('Dépasse à droite :')
      for (const c of culprits) lines.push(`• jusqu'à ${c.right} px (l=${c.width}) ${describe(c.el)}`)
    }
    out.textContent = lines.join('\n')
  }
  tick()
  const timer = setInterval(tick, 1500)
}
