<?php

namespace TueFind\MetadataVocabulary;

use function in_array;
use function is_string;

// Note: This functionality might be added directly to vufind.org in version 12 or later.
//       see also: https://github.com/vufind-org/vufind/pull/6072
class OpenGraph extends \VuFind\MetadataVocabulary\AbstractBase
{
    public function __construct(protected $configManager, protected $viewHelperManager)
    {
    }

    protected $vocabFieldToGenericFieldsMap = [

        'og:image' => 'thumbnail',
        'og:site_name' => 'site_name',
        'og:summary' => 'summary',
        'og:title' => 'title',
        'og:type' => 'type',
        'og:url' => 'canonicalUrl',

        //Disabled, since this will return "Hungarian" and not the proper locale code for now
        //'og:locale' => 'language',
        //'og:locale:alternate' => 'additionalLanguages',
    ];

    protected function getGenericData(\VuFind\RecordDriver\AbstractBase $driver)
    {
        $genericData = parent::getGenericData($driver);

        $config = $this->configManager->getConfigObject('config');

        // Types, see https://ogp.me/#types
        $allowedFormats = ['article', 'book', 'profile', 'website',
                           'video.movie', 'video.episode', 'video.tv_show', 'video.other',
                           'music.song', 'music.album', 'music.playlist', 'music.radio_station'];
        $formats = $driver->tryMethod('getFormats');
        if (!empty($formats)) {
            $mappedFormats = [];
            foreach ($formats as $format) {
                $formatLower = strtolower($format);
                if (in_array($formatLower, $allowedFormats)) {
                    $mappedFormats[] = $formatLower;
                }
            }
            $genericData['type'] = $mappedFormats;
        }

        // Image (based on thumbnail):
        // Pass URL only if the RecordDriver returns a string.
        // If an array would be returned, we might pass it to the CoverGenerator.
        // (experimental - we don't use Cover Images in TueFind yet.)
        $thumbnail = $driver->tryMethod('getThumbnail');
        if (is_string($thumbnail)) {
            $genericData['thumbnail'] = $thumbnail;
        }

        // Return the current canonical URL via View helper.
        $recordLinker = $this->viewHelperManager->get('recordLinker');
        $genericData['canonicalUrl'] = $config->Site->url . $recordLinker->getUrl($driver, ['excludeSearchId' => true]);

        // Add site_name from config
        $genericData['site_name'] = $config->Site->title;

        // Add languages
        $languages =  $driver->tryMethod('getLanguages');
        if (!empty($languages)) {
            $genericData['language'] = array_shift($languages);
            if (!empty($languages)) {
                $genericData['additionalLanguages'] = $languages;
            }
        }

        // Add summary (don't shorten it, platforms might do it themself based on their length limitations)
        $genericData['summary'] = $driver->tryMethod('getSummary');

        return $genericData;
    }
}
