<?php

namespace GlpiPlugin\Extendedforms\Form;

use CommonDBTM;
use Entity;
use Glpi\Form\Form;
use Session;

/**
 * Regras de entidade dos clientes do formulário de pesquisa, num lugar só:
 *
 * - Clientes do formulário: só os da entidade do formulário (e das filhas,
 *   se ele for recursivo). Vale para a lista do gerador de links e para a
 *   validação do link no envio.
 * - Clientes visíveis nas estatísticas: só os das entidades a que quem está
 *   vendo tem acesso. Envios de clientes fora disso não entram nas contagens,
 *   nos filtros nem no CSV.
 *
 * Tipos sem entidade (ex.: Grupo sem entidade) valem sempre.
 */
final class SurveyClientScope
{
    /**
     * Entidades onde ficam os clientes do formulário: a dele e, se ele for
     * recursivo, as filhas.
     *
     * @return int[]
     */
    public static function getFormEntities(Form $form): array
    {
        $entities_id = (int) $form->fields['entities_id'];
        if (!$form->fields['is_recursive']) {
            return [$entities_id];
        }

        return array_map('intval', array_values(getSonsOf(Entity::getTable(), $entities_id)));
    }

    /**
     * Cliente pertence ao formulário: está numa entidade do formulário ou é
     * um item recursivo de uma entidade acima dele (visível lá embaixo).
     */
    public static function isClientOfForm(CommonDBTM $client, Form $form): bool
    {
        $entities = self::getFormEntities($form);

        if ($client instanceof Entity) {
            return in_array($client->getID(), $entities, true);
        }
        if (!$client->isEntityAssign()) {
            return true;
        }

        $client_entity = (int) $client->getEntityID();
        if (in_array($client_entity, $entities, true)) {
            return true;
        }

        // Item recursivo de uma entidade acima da entidade do formulário
        return $client->isRecursive()
            && in_array($client_entity, getAncestorsOf(Entity::getTable(), (int) $form->fields['entities_id']));
    }

    /**
     * Quem está vendo as estatísticas tem acesso à entidade do cliente.
     * Cliente apagado continua aparecendo ("Cliente removido"): não dá mais
     * para saber a entidade dele.
     */
    public static function isClientVisible(string $itemtype, int $items_id): bool
    {
        if (!is_a($itemtype, CommonDBTM::class, true)) {
            return true;
        }

        $client = $itemtype::getById($items_id);
        if (!$client instanceof CommonDBTM) {
            return true;
        }
        if ($client instanceof Entity) {
            return Session::haveAccessToEntity($client->getID());
        }
        if (!$client->isEntityAssign()) {
            return true;
        }

        return Session::haveAccessToEntity($client->getEntityID(), $client->isRecursive());
    }

    /**
     * Entidades da lista de clientes do gerador: as do formulário a que quem
     * gera o link também tem acesso.
     *
     * @return int[]
     */
    public static function getGeneratorEntities(Form $form): array
    {
        return array_values(array_intersect(
            self::getFormEntities($form),
            array_map('intval', Session::getActiveEntities())
        ));
    }
}
