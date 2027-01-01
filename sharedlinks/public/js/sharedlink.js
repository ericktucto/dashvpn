(() => {
    const sharedlink = JSON.parse(document.getElementById('sharedlink').textContent)

    document.getElementById('download').addEventListener('click', () => {
        // Con text/plain el navegador añade .txt a los nombres sin extensión.
        const file = new Blob([sharedlink.contents], { type: "application/octet-stream" })
        const fileURL = URL.createObjectURL(file)
        const a = document.createElement("a")
        a.href = fileURL
        a.download = sharedlink.name
        a.click()
    })

    if (!sharedlink.qr) return

    // La librería guarda un byte por letra: se le pasan los bytes en UTF-8 para no perder tildes.
    const bytes = new TextEncoder().encode(sharedlink.contents)
    const qr = qrcode(0, 'L')
    qr.addData(String.fromCharCode(...bytes), 'Byte')
    qr.make()

    // 300 px con al menos 20 de margen y módulos de un número entero de píxeles, para que se lean bien.
    const size = 300
    const cell = Math.max(1, Math.floor((size - 40) / qr.getModuleCount()))
    const margin = Math.floor((size - cell * qr.getModuleCount()) / 2)

    const canvas = document.getElementById('qrcode')
    canvas.width = canvas.height = size
    const context = canvas.getContext('2d')
    context.fillStyle = 'white'
    context.fillRect(0, 0, size, size)
    context.translate(margin, margin)
    qr.renderTo2dContext(context, cell)
})()
