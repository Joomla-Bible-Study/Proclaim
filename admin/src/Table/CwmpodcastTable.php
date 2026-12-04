<?php

/**
 * Part of Proclaim Package
 *
 * @package    Proclaim.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 * */

namespace CWM\Component\Proclaim\Administrator\Table;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Administrator\Helper\CwmpodcastFeedFile;
use CWM\Component\Proclaim\Administrator\Lib\Cwmassets;
use Joomla\CMS\Access\Rules;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Table\Table;
use Joomla\Database\DatabaseInterface;
use Joomla\Registry\Registry;

/**
 * Podcast table class
 *
 * @package  Proclaim.Admin
 * @since    7.0.0
 */
class CwmpodcastTable extends Table
{
    /**
     * Primary Key
     *
     * @var int|null
     *
     * @since 9.0.0
     */
    public ?int $id = null;

    /**
     * Published
     *
     * @var int
     *
     * @since 9.0.0
     */
    public ?int $published = 1;

    /**
     * 1 = rewrite feed enclosures through the download-tracking redirect (on by default)
     *
     * @var int|null
     *
     * @since 10.3.3
     */
    public ?int $track_downloads = 1;

    /**
     * Location ID (multi-campus)
     *
     * @var int|null
     * @since 10.1.0
     */
    public ?int $location_id = null;

    /**
     * Title
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $title = null;

    /**
     * Website Address
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $website = null;

    /**
     * Legacy podcast URL — menu item ID for the podcast's site page.
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $podcastlink = null;

    /**
     * Description
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $description = null;

    /**
     * Subtitle
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $subtitle = null;

    /**
     * Image
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $image = null;

    /**
     * Image Height
     *
     * @var int|null
     *
     * @since 9.0.0
     */
    public ?int $imageh = null;

    /**
     * Image Width
     *
     * @var int|null
     *
     * @since 9.0.0
     */
    public ?int $imagew = null;

    /**
     * Author
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $author = null;

    /**
     * Podcast Image
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $podcastimage = null;

    /**
     * Podcast Search Words
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $podcastsearch = null;

    /**
     * File Name
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $filename = null;

    /**
     * Language of Podcast
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $language = null;

    /**
     * Editor Name
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $editor_name = null;

    /**
     * Editor Email Address
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $editor_email = null;

    /**
     * Rights holder for the feed's copyright tag. Empty falls back to the site name.
     *
     * @var string|null
     *
     * @since 10.5.1
     */
    public ?string $copyright = null;

    /**
     * Limit of the episodes in the podcast
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $podcastlimit = null;

    /**
     * Episode Title
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $episodetitle = null;

    /**
     * Custom
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $custom = null;

    /**
     * Details template ID
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $episodesubtitle = null;

    /**
     * Custom
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $customsubtitle = null;

    /**
     * Details template ID
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $detailstemplateid = null;

    /**
     * Type of link to use for podcast.
     *
     * 0 = Default is to episode.
     * 1 = Direct Link.
     * 2 = Popup Player Window with default player as internal.
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $linktype = null;

    /**
     * iTunes category for the podcast feed
     *
     * @var string|null
     * @since 10.1.0
     */
    public ?string $itunes_category = 'Religion & Spirituality';

    /**
     * iTunes subcategory for the podcast feed
     *
     * @var string|null
     * @since 10.1.0
     */
    public ?string $itunes_subcategory = 'Christianity';

    /**
     * iTunes explicit flag (true/false)
     *
     * @var string|null
     * @since 10.1.0
     */
    public ?string $itunes_explicit = 'false';

    /**
     * iTunes show type (episodic/serial)
     *
     * @var string|null
     * @since 10.1.0
     */
    public ?string $itunes_type = 'episodic';

    /**
     * Podcasting 2.0 funding/donation URL, shown as a funding button in supporting apps.
     *
     * @var string|null
     * @since 10.1.0
     */
    public ?string $funding_url = null;

    /**
     * Display text for the funding/donation link.
     *
     * @var string|null
     * @since 10.1.0
     */
    public ?string $funding_text = null;

    /**
     * Content license declaration for the podcast:license tag.
     *
     * @var string|null
     * @since 10.1.0
     */
    public ?string $podcast_license = null;

    /**
     * Link to the full license text.
     *
     * @var string|null
     * @since 10.1.0
     */
    public ?string $podcast_license_url = null;

    /**
     * Ministry/church name attribution for the podcast:publisher tag.
     *
     * @var string|null
     * @since 10.1.0
     */
    public ?string $podcast_publisher = null;

    /**
     * Ownership verification string for Podcast Index and other directories.
     *
     * @var string|null
     * @since 10.1.0
     */
    public ?string $podcast_txt_verify = null;

    /**
     * Hint to podcast directories about how often new episodes publish.
     *
     * @var string|null
     * @since 10.1.0
     */
    public ?string $update_frequency = null;

    /**
     * Created date
     *
     * @var string|null
     * @since 10.1.0
     */
    public ?string $created = null;

    /**
     * Created by user ID
     *
     * @var int|null
     * @since 10.1.0
     */
    public ?int $created_by = null;

    /**
     * Created by alias
     *
     * @var string
     * @since 10.1.0
     */
    public ?string $created_by_alias = '';

    /**
     * Modified date
     *
     * @var string|null
     * @since 10.1.0
     */
    public ?string $modified = null;

    /**
     * Modified by user ID
     *
     * @var int|null
     * @since 10.1.0
     */
    public ?int $modified_by = null;

    /**
     * Asset ID
     *
     * @var int|null
     * @since 9.0.0
     */
    public ?int $asset_id = null;

    /**
     * Access Level
     *
     * @var int|null
     * @since 9.0.0
     */
    public ?int $access = null;

    /**
     * Legacy alternate link — replaces the podcast file link on subscription.
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $alternatelink = null;

    /**
     * Legacy alternate image path for the podcast.
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $alternateimage = null;

    /**
     * Platform links JSON (multi-platform subscription links)
     *
     * @var string|null
     * @since 10.1.0
     */
    public ?string $platform_links = null;

    /**
     * Whether to show the podcast subscribe image/description block.
     *
     * @var int|null
     *
     * @since 9.0.0
     */
    public ?int $podcast_subscribe_show = null;

    /**
     * Image to use for the podcast subscription block.
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $podcast_image_subscribe = null;

    /**
     * Words to display below the podcast subscribe image.
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $podcast_subscribe_desc = null;

    /**
     * Legacy alternate link label words.
     *
     * @var string|null
     *
     * @since 9.0.0
     */
    public ?string $alternatewords = null;

    /**
     * Params
     *
     * @var string|null
     * @since 9.0.0
     */
    public ?string $params = null;

    /**
     * Checked out user ID
     *
     * @var int|null
     * @since 10.1.0
     */
    public ?int $checked_out = null;

    /**
     * Checked out time
     *
     * @var string|null
     * @since 10.1.0
     */
    public ?string $checked_out_time = null;

    /**
     * Constructor
     *
     * @param   DatabaseInterface  $db  Database connector object
     *
     * @since 9.0.0
     */
    public function __construct(&$db)
    {
        parent::__construct('#__bsms_podcast', 'id', $db);
    }

    /**
     * Refuse a podcast that is missing a required setting or holds an invalid
     * one, and tidy the rest before it is stored.
     *
     * @return  bool  True when the podcast can be stored
     *
     * @since   10.1.0
     * @throws  \UnexpectedValueException
     * @throws  \Exception
     */
    #[\Override]
    public function check(): bool
    {
        // The form requires these too, but a batch edit, or code that stores the
        // row itself, reaches only this check. Without a website the feed has no
        // address, and without a file name nothing to be written to. Artwork is
        // not refused here: a feed builds without it, and System Health names it.
        $missing = [];

        foreach (
            [
                'title'    => 'JBS_PDC_VALIDATE_TITLE_REQUIRED',
                'website'  => 'JBS_PDC_VALIDATE_WEBSITE_REQUIRED',
                'filename' => 'JBS_PDC_VALIDATE_FILENAME_REQUIRED',
            ] as $column => $key
        ) {
            if (trim((string) $this->$column) === '') {
                $missing[] = Text::_($key);
            }
        }

        if ($missing !== []) {
            throw new \UnexpectedValueException(implode('; ', $missing));
        }

        // Every save rebuilds every feed and writes it to this name
        if (CwmpodcastFeedFile::normalise((string) $this->filename) === null) {
            throw new \UnexpectedValueException(Text::_('JBS_PDC_VALIDATE_FILENAME_INVALID'));
        }

        // Normalise "Global (All Campuses)" sentinel to NULL for DB storage
        if ($this->location_id !== null && $this->location_id <= 0) {
            $this->location_id = null;
        }

        // Validate podcastlink: must be empty or a numeric menu item ID
        if (!empty($this->podcastlink) && !ctype_digit((string) $this->podcastlink)) {
            throw new \UnexpectedValueException(
                Text::_('JBS_PDC_PODCAST_URL_LEGACY_ERROR')
            );
        }

        // Validate podcast artwork image on save
        if (!empty($this->podcastimage)) {
            $fullPath = JPATH_ROOT . '/' . ltrim($this->podcastimage, '/');

            if (is_file($fullPath)) {
                $imageInfo = @getimagesize($fullPath);

                if ($imageInfo !== false) {
                    [$width, $height, $type] = $imageInfo;

                    // Block save: wrong format
                    if ($type !== IMAGETYPE_JPEG && $type !== IMAGETYPE_PNG) {
                        throw new \UnexpectedValueException(
                            Text::_('JBS_PDC_VALIDATE_IMAGE_FORMAT')
                        );
                    }

                    // Block save: too small
                    if ($width < 1400 || $height < 1400) {
                        throw new \UnexpectedValueException(
                            Text::sprintf('JBS_PDC_VALIDATE_IMAGE_TOO_SMALL', $width, $height)
                        );
                    }

                    // Warn only: too large
                    if ($width > 3000 || $height > 3000) {
                        Factory::getApplication()->enqueueMessage(
                            Text::sprintf('JBS_PDC_VALIDATE_IMAGE_TOO_LARGE', $width, $height),
                            'warning'
                        );
                    }

                    // Warn only: not square
                    if ($width !== $height) {
                        Factory::getApplication()->enqueueMessage(
                            Text::sprintf('JBS_PDC_VALIDATE_IMAGE_NOT_SQUARE', $width, $height),
                            'warning'
                        );
                    }
                }
            }
        }

        // Auto-prepend https:// to URL fields missing a schema
        // website uses type="url" (Joomla handles validation), podcastlink stores menu item IDs
        foreach (['alternatelink'] as $field) {
            if (!empty($this->$field) && !preg_match('#^[a-z][a-z0-9+\-.]*://#i', $this->$field)) {
                $this->$field = 'https://' . $this->$field;
            }
        }

        // Auto-prepend https:// to URLs in platform_links JSON
        if (!empty($this->platform_links) && \is_string($this->platform_links)) {
            try {
                $links = json_decode($this->platform_links, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $links = null;
            }

            if (\is_array($links)) {
                $changed = false;

                foreach ($links as &$link) {
                    if (
                        !empty($link['url'])
                        && !preg_match('#^[a-z][a-z0-9+\-.]*://#i', $link['url'])
                    ) {
                        $link['url'] = 'https://' . $link['url'];
                        $changed     = true;
                    }
                }

                unset($link);

                if ($changed) {
                    $this->platform_links = json_encode($links);
                }
            }
        }

        return parent::check();
    }

    /**
     * Method to bind an associative array or object to the Table instance.This
     * method only binds properties that are publicly accessible and optionally
     * takes an array of properties to ignore when binding.
     *
     * @param   mixed  $array  An associative array or object to bind to the Table instance.
     * @param   mixed  $ignore  An optional array or space-separated list of properties to ignore while binding.
     *
     * @return  bool  True on success.
     *
     * @link    http://docs.joomla.org/Table/bind
     * @since   11.1
     */
    #[\Override]
    public function bind($array, $ignore = ''): bool
    {
        if (isset($array['params']) && \is_array($array['params'])) {
            $registry = new Registry();
            $registry->loadArray($array['params']);
            $array['params'] = (string)$registry;
        }

        // Bind the rules.
        if (isset($array['rules']) && \is_array($array['rules'])) {
            $rules = new Rules($array['rules']);
            $this->setRules($rules);
        }

        // JSON-encode platform_links subform array for DB storage
        if (isset($array['platform_links']) && \is_array($array['platform_links'])) {
            $array['platform_links'] = json_encode(
                array_values($array['platform_links']),
                JSON_THROW_ON_ERROR
            );
        }

        // Cast typed int properties to prevent PHP 8.3 TypeError when form posts strings
        foreach ([
            'id', 'published', 'location_id', 'imageh', 'imagew',
            'created_by', 'modified_by', 'asset_id', 'access', 'checked_out',
        ] as $field) {
            if (isset($array[$field])) {
                $array[$field] = $array[$field] !== '' ? (int) $array[$field] : null;
            }
        }

        return parent::bind($array, $ignore);
    }

    /**
     * Method to store a row in the database from the Table instance properties.
     * If a primary key value is set the row with that primary key value will be
     * updated with the instance property values.  If no primary key value is set
     * a new row will be inserted into the database with the properties from the
     * Table instance.
     *
     * @param   bool  $updateNulls  True to update fields even if they are null.
     *
     * @return  bool  True on success.
     *
     * @link    https://docs.joomla.org/Table/store
     * @since   11.1
     */
    #[\Override]
    public function store($updateNulls = false): bool
    {
        $result = parent::store($updateNulls);

        // Unconditional: Table::store() runs its asset block even when the
        // INSERT threw, so a failed save leaves a com_proclaim.<section>.0 row
        // behind for a record that was never created.
        Cwmassets::stripEmptyAssetRow($this);

        return $result;
    }

    /**
     * Method to compute the default name of the asset.
     * The default name is in the form `table_name.id`
     * where id is the value of the primary key of the table.
     *
     * @return      string
     *
     * @since       1.6
     */
    #[\Override]
    protected function _getAssetName(): string
    {
        $k = $this->_tbl_key;

        return 'com_proclaim.podcast.' . (int)$this->$k;
    }

    /**
     * Method to return the title to use for the asset table.
     *
     * @return      string
     *
     * @since       1.6
     */
    #[\Override]
    protected function _getAssetTitle(): string
    {
        return 'JBS Podcast: ' . $this->title;
    }

    /**
     * Method to get the parent asset under which to register this one.
     * By default, all assets are registered to the ROOT node with ID 1.
     * The extended class can define a table and id to lookup.  If the
     * asset does not exist it will be created.
     *
     * @param   ?Table  $table  A Table object for the asset parent.
     * @param   null                          $id     Id to look up
     *
     * @return  int
     *
     * @since   11.1
     */
    #[\Override]
    protected function _getAssetParentId(?Table $table = null, $id = null): int
    {
        // Parent to the section, so a rule on com_proclaim.podcast reaches
        // this record's own asset instead of being bypassed by it.
        return Cwmassets::sectionParentId('podcast');
    }
}
