<?php

namespace TueFindSearch\Backend\Solr;

use VuFindSearch\ParamBag;

class HandlerMap extends \VuFindSearch\Backend\Solr\HandlerMap
{
    protected function apply(
        ParamBag $params,
        array $defaults,
        array $appends,
        array $invariants
    ) {
        parent::apply($params, $defaults, $appends, $invariants);

        // We cannot put this logic to QueryBuilder since QueryBuilder
        // will only be executed if there is an actual query.
        // The changes here will also affect e.g. if only fields for a single record
        // are queried, e.g. when searching for record versions within the record full view.
        $final = $params->getArrayCopy();

        // Note: Also check invariants in solrconfig.xml for multiLanguageQueryParser-related overrides

        $params->exchangeArray($final);
    }
}
