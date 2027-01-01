// navigator.clipboard solo existe en https y en localhost. Con http:// y una IP
// queda el metodo antiguo: seleccionar un texto y pedir al navegador que lo copie.
export async function copyText(text: string): Promise<boolean> {
    try {
        await navigator.clipboard.writeText(text)
        return true
    } catch {
        return copySelection(text)
    }
}

function copySelection(text: string): boolean {
    const previous = document.activeElement
    const area = document.createElement('textarea')
    area.value = text
    area.readOnly = true
    area.className = 'fixed top-0 opacity-0 pointer-events-none'
    // Dentro del dialogo abierto: este no deja que el foco salga, y sin foco no se copia.
    const parent = previous?.closest('[role=dialog]') ?? document.querySelector('[role=dialog]') ?? document.body
    parent.append(area)
    area.select()
    try {
        return document.execCommand('copy')
    } catch {
        return false
    } finally {
        area.remove()
        if (previous instanceof HTMLElement) previous.focus()
    }
}
