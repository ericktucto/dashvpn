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

    render()
})()
