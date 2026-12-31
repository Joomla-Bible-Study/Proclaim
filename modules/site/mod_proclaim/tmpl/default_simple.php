<?php

/**
 * Mod_Proclaim core file
 *
 * @package         Proclaim
 * @subpackage      mod_proclaim
 * @copyright   (C) 2026 CWM Team All rights reserved
 * @license         GNU General Public License version 2 or later; see LICENSE.txt
 * @link            https://www.christianwebministries.org
 * */

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;

// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Proclaim\Site\Helper\Cwmlisting;
use Joomla\CMS\Language\Text;
use Joomla\Registry\Registry;

/** @var Registry $params */
$show_link = $params->get('show_link', 1);

$Listing = new Cwmlisting(); ?>

<div class="row col-12">
    <h5>
        <?php
        echo Text::_('JBS_CMN_TEACHINGS'); ?>
    </h5>
</div>

<?php
/** @var stdClass $list */
foreach ($list as $study) {
    ?>
    <div class="page-header">
        <p itemprop="headline">
            <?php
            echo htmlspecialchars($study->studytitle, ENT_QUOTES, 'UTF-8'); ?>        </p>
    </div>
    <dl class="article-info text-muted">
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
            <span class="fa-solid fa-user fa-fw" aria-hidden="true"></span>
            <span itemprop="name"><?php
                echo htmlspecialchars((string) $study->teachername, ENT_QUOTES, 'UTF-8'); ?></span></dd>

        <dd class="category-name">
            <span class="fa-solid fa-book-bible" aria-hidden="true"></span>
            <?php
            echo $study->scripture1; ?>    </dd>

        <dd class="published">
            <span class="fa-solid fa-calendar fa-fw" aria-hidden="true"></span>
            <time datetime="<?php echo $study->studydate; ?>" itemprop="datePublished">
                <?php
                echo $study->studydate; ?>    </time>
        </dd>
    </dl>
    <div itemprop="articleBody" class="com-content-article__body">
        <?php
        echo $study->media; ?>    </div>
    <div>
        <hr/>
    </div>
    <?php
} ?>

<div class="row">
    <div class="col-12">
        <?php
        if ($params->get('show_link') > 0) {
            /** @var string $link */
            echo $link;
        }
?>
    </div>
</div>
<!--end of footer div-->
<!--end container -->
