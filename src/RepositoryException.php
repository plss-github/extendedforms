<?php

namespace GlpiPlugin\Extendedforms;

use RuntimeException;

/**
 * Erro de uma operação do repositório de perguntas (ex.: a pergunta já é
 * cópia de um modelo). As páginas do plugin mostram uma mensagem em vez de
 * um erro 500. Classe própria para não capturar junto as exceções HTTP do
 * GLPI (acesso negado etc.), que também herdam de RuntimeException.
 */
final class RepositoryException extends RuntimeException {}
