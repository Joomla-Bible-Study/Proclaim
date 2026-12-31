<?php

/**
 * Unit tests for keeping a server secret's Clear tick through validation
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

namespace CWM\Component\Proclaim\Tests\Admin\Model;

use CWM\Component\Proclaim\Administrator\Model\CwmserverModel;
use CWM\Component\Proclaim\Tests\ProclaimTestCase;
use Joomla\CMS\Form\Form;

/**
 * The Clear tick beside a masked server secret reaches save().
 *
 * The form defines the secret but not its `_clear` marker, so the form filter
 * drops the marker; validate() copies it back for the server type's secrets.
 *
 * @since  __DEPLOY_VERSION__
 */
class CwmserverClearMarkerTest extends ProclaimTestCase
{
    /**
     * A ticked marker for a secret of the type is copied into the validated data.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testTickedMarkerIsCarried(): void
    {
        $raw       = ['params' => ['access_token' => '', 'access_token_clear' => '1']];
        $validated = ['params' => ['access_token' => '']];

        $result = CwmserverModel::carryClearMarkers($raw, $validated, ['access_token']);

        $this->assertSame('1', $result['params']['access_token_clear']);
    }

    /**
     * An unticked marker, or one for a param that is not a secret of the type,
     * is not carried.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testUntickedOrForeignMarkersAreNotCarried(): void
    {
        $raw       = ['params' => ['access_token_clear' => '', 'path_clear' => '1']];
        $validated = ['params' => ['access_token' => '']];

        $result = CwmserverModel::carryClearMarkers($raw, $validated, ['access_token']);

        $this->assertArrayNotHasKey('access_token_clear', $result['params']);
        $this->assertArrayNotHasKey('path_clear', $result['params']);
    }

    /**
     * Joomla's form filter drops the marker, which is why it has to be carried:
     * a form that defines only the secret returns data without the tick.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testFormFilterDropsTheMarker(): void
    {
        $form = new Form('cwmserver.cleartest');
        $form->load('<form><fields name="params"><field name="access_token" type="text"/></fields></form>');

        $raw      = ['params' => ['access_token' => '', 'access_token_clear' => '1']];
        $filtered = $form->filter($raw);

        $this->assertArrayNotHasKey('access_token_clear', $filtered['params'] ?? []);

        $result = CwmserverModel::carryClearMarkers($raw, $filtered, ['access_token']);

        $this->assertSame('1', $result['params']['access_token_clear']);
    }

    /**
     * validate() carries the markers for the secrets of the submitted server type.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    public function testValidateCarriesTheTypesMarkers(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 4) . '/admin/src/Model/CwmserverModel.php');

        $this->assertMatchesRegularExpression(
            '/public function validate\(\$form, \$data, \$group = null\).*?carryClearMarkers\(\(array\) \$data, \$validated, \$this->getSecretParamKeys\(\$type\)\)/s',
            $source
        );
    }
}
