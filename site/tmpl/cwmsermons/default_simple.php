<?php

/**
 * Part of Proclaim Package
 *
 * @package        Proclaim.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license        GNU General Public License version 2 or later; see LICENSE.txt
 * @link           https://www.christianwebministries.org
 * */

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

/** @var CWM\Component\Proclaim\Site\View\Cwmsermons\HtmlView $this */

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;

$app       = Factory::getApplication();
$user      = $app->getIdentity();
$userId    = $user->id;
$listOrder = $this->escape($this->state->get('list.ordering'));
$listDirn  = $this->escape($this->state->get('list.direction'));
$archived  = $this->state->get('filter.published') == 2;
$trashed   = $this->state->get('filter.published') == -2;
$saveOrder = $listOrder === 'study.ordering';
$columns   = 12;

// Add template accent color for pagination
$accentColor = $this->params->get('backcolor', '#287585');
$wa = $this->getDocument()->getWebAssetManager();
$wa->addInlineStyle(":root { --proclaim-accent-color: {$accentColor}; }");
$wa->addInlineStyle('img { border-radius: 4px; }');

?>
<div class="row col-12">
    <h4>
        <?php
        echo Text::_('JBS_CMN_TEACHINGS'); ?>
    </h4>
</div>
<div class="row dropdowns"
     style="background-color:#A9A9A9; margin:0 -5px; padding:4px 4px; border:1px solid #C5C1BE; position:relative; -webkit-border-radius:10px;">
</div>
<?php
foreach ($this->items as $this->item) {
    ?>
    <div class="page-header">
        <h5 itemprop="headline">
            <?php
            echo $this->escape($this->item->studytitle); ?>        </h5>
    </div>
    <dl class="article-info text-muted" style="display: grid;">
        <?php // ⚠️ A <dl> must open with a <dt>. This block was copied from Joomla's
            // own info_block layout, which has one, and the <dt> did not come with
            // it -- so assistive technology announced a definition list and then
            // found no terms in it. WCAG 2.1.3.1, level A.
            //
            // visually-hidden rather than shown: core makes its equivalent optional
            // because the heading is clutter for a sighted reader, and this layout
            // has never displayed one. The term is for the screen reader. ?>
        <dt class="article-info-term visually-hidden"><?php echo Text::_('JBS_CMN_INFO'); ?></dt>

        <dd class="createdby" itemprop="author" itemscope="" itemtype="https://schema.org/Person">
            <i class="fa-solid fa-user fa-fw" aria-hidden="true"></i>
            <span itemprop="name"><?php
                echo $this->escape($this->item->teachername); ?></span></dd>

        <dd class="category-name">
            <i class="fa-solid fa-book-bible" aria-hidden="true"></i>
            <?php
            echo $this->item->scripture1; ?>    </dd>

        <dd class="published">
            <i class="fa-solid fa-calendar fa-fw" aria-hidden="true"></i>
            <time datetime="2022-07-14T12:19:37-07:00" itemprop="datePublished">
                <?php
                echo $this->item->studydate; ?>    </time>
        </dd>
    </dl>
    <div itemprop="articleBody" class="com-content-article__body">
        <?php
        echo $this->item->media; ?>    </div>
    <div>
        <hr/>
    </div>
    <?php
} ?>
<div class="pagination-container pagelinks">
    <?php echo $this->pagination->getPageslinks(); ?>
</div>
