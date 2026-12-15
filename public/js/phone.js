/**
 * Máscara da pergunta "Telefone" (src/Form/QuestionTypePhone.php): enquanto
 * a pessoa digita, o número vira (11) 98765-4321 ou (11) 3456-7890.
 *
 * Só age nos campos com data-extendedforms-phone (o atributo vem do próprio
 * tipo do plugin), por um ouvinte no documento: funciona também em perguntas
 * que aparecem depois, sem depender de nada do GLPI. O servidor valida e
 * formata de novo ao enviar.
 */
(function () {
    if (window.extendedformsPhone) {
        return;
    }
    window.extendedformsPhone = true;

    const format = (value) => {
        // Como no servidor (QuestionTypePhone::digits): sem o +55 do país e
        // sem o 0 de discagem interurbana
        let digits = value.replace(/\D/g, '');
        if (digits.length > 11 && digits.startsWith('55')) {
            digits = digits.slice(2);
        }
        if (digits.length > 10 && digits.startsWith('0')) {
            digits = digits.slice(1);
        }
        digits = digits.slice(0, 11);
        if (digits.length === 0) {
            return '';
        }
        if (digits.length <= 2) {
            return `(${digits}`;
        }
        const ddd = digits.slice(0, 2);
        const number = digits.slice(2);
        // Celular (9 dígitos) quebra depois do 5º; fixo (8), depois do 4º
        const split = number.length > 8 ? 5 : 4;
        if (number.length <= split) {
            return `(${ddd}) ${number}`;
        }
        return `(${ddd}) ${number.slice(0, split)}-${number.slice(split)}`;
    };

    document.addEventListener('input', (event) => {
        const input = event.target;
        if (!(input instanceof HTMLInputElement) || !input.matches('[data-extendedforms-phone]')) {
            return;
        }
        // Apagando a pontuação (ex.: o hífen), deixa a pessoa apagar
        if (event.inputType && event.inputType.startsWith('delete')) {
            return;
        }
        input.value = format(input.value);
    });
})();
