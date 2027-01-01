(() => {
    const input = document.getElementById('inputcode')
    const boxes = document.querySelectorAll('#showcode span')

    // Muestra cada número en su casilla y marca la que toca escribir.
    function render() {
        const code = input.value
        const active = Math.min(code.length, boxes.length - 1)
        boxes.forEach((box, i) => {
            box.textContent = code[i] ?? ''
            box.classList.toggle('active', i === active)
        })
    }

    input.addEventListener('keydown', (e) => {
        if (e.ctrlKey || e.metaKey) return
        if (
            !/[0-9]/.test(e.key) &&
            !['Backspace', 'Tab', 'Enter'].includes(e.key)
        ) {
            e.preventDefault()
        }
    })

    input.addEventListener('input', () => {
        input.value = input.value
            .replace(/\D/g, '') // elimina todo lo que no sea número
            .slice(0, 6)
        render()
    })

    // Un doble clic en el botón enviaría el código dos veces, y un link de un solo uso
    // mostraría la segunda respuesta: «Ya se usó».
    let sent = false
    document.getElementById('formotp').addEventListener('submit', (e) => {
        if (sent) e.preventDefault()
        sent = true
    })
    // Al volver atrás el navegador puede recuperar la página tal como estaba.
    window.addEventListener('pageshow', () => { sent = false })
    // Al detener la carga la página sigue abierta. Los navegadores sin esta API tienen que recargar.
    window.navigation?.addEventListener('navigateerror', () => { sent = false })

    render()
})()
