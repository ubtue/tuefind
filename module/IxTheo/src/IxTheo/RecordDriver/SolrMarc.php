<?php

namespace IxTheo\RecordDriver;

use VuFindSearch\Command\SearchCommand;
use VuFindSearch\Query\Query;

use function count;

class SolrMarc extends SolrDefault
{
    public const SUBITO_BROKER_ID = 'IXTHEO';

    // ISIL to e.g. determine the correct default local data block. Should be overridden in child classes.
    public const ISIL_DEFAULT = 'DE-Tue135'; // Index theologicus der Universitätsbibliothek Tübingen

    /**
     * @param  array $properties associative array with name => value
     * @return int
     */
    public function getChildRecordCountWithProperties($properties)
    {
        // Shortcut: if this record is not the top record, let's not find out the
        // count. This assumes that contained records cannot contain more records.
        if (
            !$this->containerLinking
            || empty($this->fields['is_hierarchy_id'])
            || null === $this->searchService
        ) {
            return 0;
        }

        $safeId         = addcslashes($this->fields['is_hierarchy_id'], '"');

        $query_string   = 'hierarchy_parent_id:"' . $safeId . '"';
        foreach ($properties as $key => $value) {
            $query_string .= ' AND ' . $key . ':"' . addcslashes($value, '"') . '"';
        }

        $query = new Query(
            $query_string
        );
        $searchCommand = new SearchCommand('Solr', $query);
        return $this->searchService->invoke($searchCommand)->getResult()->getTotal();
    }

    private function getSubfieldPairs($field_tag, $first_subfield_code, $second_subfield_code)
    {
        $matches = [];
        $first_subfield_contents = null;
        foreach ($this->getMarcReader()->getFields($field_tag) as $field) {
            foreach ($this->getMarcReader()->getSubfields($field) as $subfield) {
                $subfield_code = $subfield;
                if ($subfield_code == $first_subfield_code) {
                    if ($first_subfield_contents != null) {
                        $matches[] = $first_subfield_contents . '|';
                    }
                    $first_subfield_contents = $subfield;
                } elseif ($subfield_code == $second_subfield_code) {
                    if ($first_subfield_contents != null) {
                        $matches[] = $first_subfield_contents . '|' . $subfield;
                        $first_subfield_contents = null;
                    }
                }
            }
            if ($first_subfield_contents != null) {
                $matches[] = $first_subfield_contents . '|';
            }
        }

        return $matches;
    }

    public function getEnclosedTitlesWithAuthors()
    {
        return array_merge($this->getSubfieldPairs('249', 'a', 'v'), $this->getSubfieldPairs('505', 't', 'r'));
    }

    public function getKeyWordChains()
    {
        if (isset($this->fields['key_word_chains'])) {
            $keywordchains = $this->fields['key_word_chains'];
            // Currently topic fields are also copied
            // These contain GND numbers and other stuff that should
            // not be displayed in keywordchains
            // As to topics VuFind directly evaluates the full records
            // and can thus directly filter out number subfields
            // We lose this information when evaluating the SOLR field
            // and thus have to filter manually
            $keywordchains = preg_replace('/\sgnd\s/', '', $keywordchains);
            $keywordchains = preg_replace('/\(\w{2}-\d{3}\)[\dX-]+\s*/', '', $keywordchains);
            return $keywordchains;
        } else {
            return '';
        }
    }

    /**
     * Returns persistent identifiers as array
     * e.g. array('DOI' => array(<doi1>, <doi2>),
     *            'URN' => array(<urn1>, <urn2>),);
     *
     * keys like 'DOI' will only exist if at last 1 DOI is available
     *
     * @return array
     */
    public function getTypesAndPersistentIdentifiers()
    {
        $result  = [];
        $rawdata = $this->fields['types_and_persistent_identifiers'] ?? [];

        foreach ($rawdata as $entry) {
            $entry_splitted = explode(':', $entry, 2);
            $result_type    = $entry_splitted[0];
            $result_value   = $entry_splitted[1];

            if (!isset($result[$result_type])) {
                $result[$result_type] = [];
            }
            $result[$result_type][] = $result_value;
        }

        return $result;
    }

    public function getCollectionsHierarchyRaw(): array
    {
        $collectionsHierarchy = [];

        foreach ($this->getLOKBlockDefault() as $lokField) {
            $is866 = false;
            $x = null;

            foreach ($lokField['subfields'] as $subfield) {
                if ($subfield['code'] == '0') {
                    if ($subfield['data'] == '866  ') {
                        $is866 = true;
                    }
                } elseif ($subfield['code'] == 'x') {
                    $x = $subfield['data'];
                }
            }

            if ($is866 && $x != null && str_contains($x, 'SPQUE')) {
                $markers = ['SPQUE', 'SPSAM', 'SPUSM', 'SPSYS'];
                $parts = explode('#', $x);
                $relevantParts = array_values(array_diff($parts, $markers));
                $collectionsHierarchy[] = $relevantParts;
            }
        }

        return $collectionsHierarchy;
    }

    public function getVDNumbers(): string
    {
        $_024_fields = $this->getMarcReader()->getFields('024');
        if (!$_024_fields) {
            return '';
        }
        $vd_numbers = [];
        foreach ($_024_fields as $_024_field) {
            $subfields = $this->getSubfieldArray($_024_field, ['a', '2'], false);
            if ($subfields && count($subfields) == 2) {
                if (preg_match('/vd1[678]/i', $subfields[1])) {
                    array_push($vd_numbers, $subfields[0]);
                }
            }
        }
        return implode('; ', $vd_numbers);
    }

    public function getInvalidVDNumbers(): string
    {
        $_024_fields = $this->getMarcReader()->getFields('024');
        if (!$_024_fields) {
            return '';
        }
        $invalid_vd_numbers = [];
        foreach ($_024_fields as $_024_field) {
            $subfields = $this->getSubfieldArray($_024_field, ['z', '2'], false);
            if ($subfields && count($subfields) == 2) {
                if (preg_match('/vd1[678]/i', $subfields[1])) {
                    array_push($invalid_vd_numbers, $subfields[0]);
                }
            }
        }
        return implode('; ', $invalid_vd_numbers);
    }
}
