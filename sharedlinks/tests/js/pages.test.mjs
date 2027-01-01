// Los scripts de las páginas del visitante. Se ejecutan con: node --test tests/js/*.test.mjs
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

// Carga un script de public/js con una página mínima. Devuelve sus elementos por id.
function load(script, texts = {}) {
    const elements = {}
    const element = (id) => elements[id] ??= {
        value: '',
        textContent: texts[id] ?? '',
        listeners: {},
        addEventListener(type, listener) { this.listeners[type] = listener },
        click() { this.clicked = true },
    }
    const document = {
        getElementById: element,
        querySelectorAll: () => [],
        createElement: element,
    }
    const code = readFileSync(new URL(`../../public/js/${script}`, import.meta.url), 'utf8')
    const window = Object.assign(element('window'), { navigation: element('navigation') })
    new Function('document', 'window', code)(document, window)

    return elements
}

// Envía el formulario y dice si la petición sale.
function submit(elements) {
    let sent = true
    elements.formotp.listeners.submit({ preventDefault: () => { sent = false } })

    return sent
}

test('un doble clic envía el código una sola vez', () => {
    const page = load('app.js')

    assert.equal(submit(page), true)
    assert.equal(submit(page), false)
})

test('deja enviar otra vez si se detuvo la carga', () => {
    const page = load('app.js')

    // Al detener la carga la página sigue abierta, sin otro pageshow.
    submit(page)
    page.navigation.listeners.navigateerror()
    assert.equal(submit(page), true)
})

test('descarga el archivo con el nombre que se compartió', async (t) => {
    let file
    t.mock.method(URL, 'createObjectURL', (blob) => { file = blob; return 'blob:x' })
    const page = load('sharedlink.js', {
        sharedlink: JSON.stringify({ name: 'id_ed25519', contents: 'clave ñ\n', qr: false }),
    })
    page.download.listeners.click()

    assert.equal(page.a.download, 'id_ed25519')
    assert.equal(await file.text(), 'clave ñ\n')
    assert.equal(file.type, 'application/octet-stream')
})
