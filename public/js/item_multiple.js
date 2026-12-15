/**
 * Chave "Permitir múltiplas escolhas" na pergunta "Objetos do GLPI" do editor
 * de formulários ("Listas suspensas" não tem a chave).
 *
 * O GLPI não deixa um plugin mudar o tipo nativo, então a seleção múltipla
 * fica num tipo do plugin (src/Form/QuestionTypeItemMultiple.php) com o mesmo
 * nome do nativo. Este script:
 * - põe a chave, desligada, nas perguntas nativas (as do tipo do plugin já
 *   vêm com ela ligada do servidor);
 * - ao ligar ou desligar, troca o tipo da pergunta pelo seletor de tipo do
 *   próprio editor e devolve o tipo de objeto que estava escolhido;
 * - esconde o tipo do plugin da lista do seletor, para não aparecer duas
 *   vezes "Objetos do GLPI".
 *
 * O valor padrão volta a "-----" na troca (o GLPI recarrega essa lista).
 */
(function () {
    if (window.extendedformsItemMultiple) {
        return;
    }
    window.extendedformsItemMultiple = true;

    const NATIVE_TO_MULTIPLE = {
        'Glpi\\Form\\QuestionType\\QuestionTypeItem': 'GlpiPlugin\\Extendedforms\\Form\\QuestionTypeItemMultiple',
    };
    const MULTIPLE_TO_NATIVE = Object.fromEntries(
        Object.entries(NATIVE_TO_MULTIPLE).map(([native, multiple]) => [multiple, native])
    );
    const TOGGLE = '[data-extendedforms-item-multiple]';
    const OPTIONS = '[data-glpi-form-editor-specific-question-options]';

    // Opções do select2 do seletor de tipo: o id termina com o valor da opção
    const style = document.createElement('style');
    style.textContent = Object.values(NATIVE_TO_MULTIPLE)
        .map((type) => `.select2-results__option[id$="-${CSS.escape(type)}"]`)
        .join(',\n') + ' { display: none !important; }';
    document.head.appendChild(style);

    const getType = (question) => question
        .find('[name="type"], [data-glpi-form-editor-original-name="type"]')
        .first()
        .val();

    /** Chave desligada, copiada da que o servidor desenhou (já traduzida). */
    const buildToggle = () => {
        const source = $(`[data-glpi-form-editor-question-template="${CSS.escape(Object.values(NATIVE_TO_MULTIPLE)[0])}"] ${TOGGLE}`).first();
        if (source.length === 0) {
            return null;
        }
        const toggle = source.clone();
        toggle.find('input').prop('checked', false).removeAttr('checked');
        return toggle;
    };

    /** Põe a chave nas perguntas nativas e nos modelos de pergunta nova. */
    const inject = () => {
        const toggle = buildToggle();
        if (toggle === null) {
            return;
        }

        // Modelos usados pelo editor ao criar uma pergunta ou trocar o tipo
        for (const native of Object.keys(NATIVE_TO_MULTIPLE)) {
            const options = $(`[data-glpi-form-editor-question-template="${CSS.escape(native)}"] ${OPTIONS}`);
            if (options.length && options.find(TOGGLE).length === 0) {
                options.append(toggle.clone());
            }
        }

        // Perguntas já no formulário
        $('[data-glpi-form-editor-question]').each((index, element) => {
            const question = $(element);
            const options = question.find(OPTIONS).first();
            if (NATIVE_TO_MULTIPLE[getType(question)] && options.find(TOGGLE).length === 0) {
                options.append(toggle.clone());
            }
        });
    };

    // O tipo escondido também não pode ser escolhido pelo teclado no seletor:
    // só a chave troca para ele (ela muda o valor sem passar pelo select2)
    $(document).on('select2:selecting', '[data-glpi-form-editor-question-type-selector]', (event) => {
        const id = event.params?.args?.data?.id;
        if (id && MULTIPLE_TO_NATIVE[id]) {
            event.preventDefault();
        }
    });

    // Tipo de objeto a devolver depois da troca, por pergunta
    const pending = new WeakMap();

    $(document).on('change', `${TOGGLE} input`, (event) => {
        const question = $(event.currentTarget).closest('[data-glpi-form-editor-question]');
        const current = getType(question);
        const target = event.currentTarget.checked ? NATIVE_TO_MULTIPLE[current] : MULTIPLE_TO_NATIVE[current];
        if (!target) {
            return;
        }

        const checkbox = event.currentTarget;
        const type_select = question.find('[data-glpi-form-editor-question-type-selector]');
        // Um clique novo antes de a troca anterior terminar mantém o tipo de
        // objeto do primeiro clique (o seletor de objetos já pode ter voltado
        // ao padrão no meio da troca)
        const previous = pending.get(question[0]);
        const data = {
            type: target,
            itemtype: previous ? previous.itemtype : question.find('[data-glpi-form-editor-question-sub-type-selector]').val(),
        };
        pending.set(question[0], data);
        type_select.val(target).trigger('change');

        // O GLPI pode recusar a troca (pergunta usada em condições) e voltar o
        // seletor sem avisar ninguém. Enquanto a troca não acontece, confere:
        // se o seletor voltou, a chave volta junto.
        const started = Date.now();
        const watch = setInterval(() => {
            if (pending.get(question[0]) !== data) {
                clearInterval(watch); // troca feita (evento abaixo) ou outro clique assumiu
            } else if (type_select.val() !== target) {
                clearInterval(watch);
                pending.delete(question[0]);
                checkbox.checked = !checkbox.checked;
            } else if (Date.now() - started > 15000) {
                clearInterval(watch);
                pending.delete(question[0]); // não deixa pendência velha para o próximo clique
            }
        }, 200);
    });

    $(document).on('glpi-form-editor-question-type-changed', (event, question, type) => {
        inject();

        const data = pending.get(question[0]);
        if (!data || data.type !== type) {
            return;
        }
        pending.delete(question[0]);

        const sub_types = question.find('[data-glpi-form-editor-question-sub-type-selector]');
        if (data.itemtype && sub_types.find(`option[value="${CSS.escape(data.itemtype)}"]`).length) {
            sub_types.val(data.itemtype).trigger('change');
        }
    });

    $(() => inject());
})();
