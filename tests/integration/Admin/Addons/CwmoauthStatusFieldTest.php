<?php

/**
 * Integration tests for the YouTube server form's OAuth connection status.
 *
 * @package    Proclaim.Tests
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Proclaim\Tests\Integration\Admin\Addons;

use CWM\Component\Proclaim\Administrator\Addons\Servers\Youtube\Field\YoutubeOAuthStatusField;
use CWM\Component\Proclaim\Tests\Integration\IntegrationTestCase;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\Database\DatabaseDriver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * The status on the YouTube server form must follow the stored server record.
 *
 * The bound form can't carry the connection: Form::bindLevel() drops params
 * keys that have no field definition, and the OAuth token and its flag have
 * none. Only the stored row decides, as it does for the stream-mode switch.
 *
 * @since  __DEPLOY_VERSION__
 */
#[CoversClass(YoutubeOAuthStatusField::class)]
class CwmoauthStatusFieldTest extends IntegrationTestCase
{
    /**
     * The database, inside a transaction each test rolls back.
     *
     * @var    DatabaseDriver
     * @since  __DEPLOY_VERSION__
     */
    private DatabaseDriver $db;

    /**
     * Begin a transaction so seeded servers roll back.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!\defined('PROCLAIM_TEST_DB_AVAILABLE') || !PROCLAIM_TEST_DB_AVAILABLE) {
            $this->markTestSkipped('Database not available for integration tests');
        }

        $this->db = Factory::getContainer()->get(DatabaseDriver::class);
        $this->db->transactionStart();
    }

    /**
     * Roll the seeded rows back and clear the request id.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->transactionRollback();
            Factory::getApplication()->getInput()->set('id', null);
        }

        parent::tearDown();
    }

    /**
     * A server with a stored OAuth token is connected.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aServerWithAStoredTokenIsConnected(): void
    {
        $id = $this->insertServer($this->connectedParams());
        Factory::getApplication()->getInput()->set('id', $id);

        $this->assertTrue((new YoutubeOAuthStatusField())->isServerConnected());
    }

    /**
     * Client credentials alone are not a connection.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aServerWithOnlyCredentialsIsNotConnected(): void
    {
        $id = $this->insertServer(['client_id' => 'abc', 'client_secret' => 'def']);
        Factory::getApplication()->getInput()->set('id', $id);

        $this->assertFalse((new YoutubeOAuthStatusField())->isServerConnected());
    }

    /**
     * A new, unsaved server is not connected.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     */
    #[Test]
    public function aNewUnsavedServerIsNotConnected(): void
    {
        Factory::getApplication()->getInput()->set('id', 0);

        $this->assertFalse((new YoutubeOAuthStatusField())->isServerConnected(), 'OAuth cannot exist before the first save');
    }

    /**
     * A connected server shows Connected and Disconnect, although binding drops
     * the token and its flag from the form.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     * @throws  \ReflectionException
     */
    #[Test]
    public function aConnectedServerShowsConnectedThoughTheFormHoldsNoToken(): void
    {
        $params = $this->connectedParams();
        $id     = $this->insertServer($params);
        Factory::getApplication()->getInput()->set('id', $id);

        $form = $this->boundForm($params);

        $this->assertNull(
            $form->getValue('access_token', 'params'),
            'Binding keeps only declared fields, so the form never sees the flag'
        );

        $html = $this->renderInput($form);

        $this->assertStringContainsString('id="youtube-oauth-disconnect-btn"', $html);
        $this->assertStringContainsString('badge bg-success', $html);
        $this->assertStringNotContainsString('id="youtube-oauth-connect-btn"', $html);
    }

    /**
     * A server with credentials but no token shows Not Connected and Connect.
     *
     * @return  void
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     * @throws  \ReflectionException
     */
    #[Test]
    public function anUnconnectedServerOffersConnect(): void
    {
        $params = ['client_id' => 'abc', 'client_secret' => 'def'];
        $id     = $this->insertServer($params);
        Factory::getApplication()->getInput()->set('id', $id);

        $html = $this->renderInput($this->boundForm($params));

        $this->assertStringContainsString('id="youtube-oauth-connect-btn"', $html);
        $this->assertStringContainsString('badge bg-secondary', $html);
        $this->assertStringNotContainsString('id="youtube-oauth-disconnect-btn"', $html);
    }

    /**
     * The params saveOAuthTokens() stores after a successful connection.
     *
     * @return  array  Client credentials, the token data, the refresh token and the flag
     *
     * @since   __DEPLOY_VERSION__
     */
    private function connectedParams(): array
    {
        return [
            'client_id'           => 'abc',
            'client_secret'       => 'def',
            'oauth_token'         => ['access_token' => 'tok', 'refresh_token' => 'ref'],
            'oauth_refresh_token' => 'ref',
            'access_token'        => 'tok',
        ];
    }

    /**
     * A server form bound to the given params, declaring only the credential
     * fields, as youtube.xml does.
     *
     * @param   array  $params  The stored server params.
     *
     * @return  Form  The bound form
     *
     * @since   __DEPLOY_VERSION__
     */
    private function boundForm(array $params): Form
    {
        $form = new Form('com_proclaim.cwmserver.oauthstatus');
        $form->load(
            '<form><fields name="params"><fieldset name="youtube_oauth">'
            . '<field name="client_id" type="text"/>'
            . '<field name="client_secret" type="text"/>'
            . '</fieldset></fields></form>'
        );
        $form->bind(['params' => $params]);

        return $form;
    }

    /**
     * Render the status field's input markup against a bound form.
     *
     * @param   Form  $form  The bound server form.
     *
     * @return  string  The status badge, its button and the field's script
     *
     * @since   __DEPLOY_VERSION__
     * @throws  \Exception
     * @throws  \ReflectionException
     */
    private function renderInput(Form $form): string
    {
        $field = new YoutubeOAuthStatusField($form);

        $this->assertTrue($field->setup(new \SimpleXMLElement('<field name="oauth_status" type="YoutubeOAuthStatus"/>'), '', 'params'));

        $method = new \ReflectionMethod($field, 'getInput');

        return (string) $method->invoke($field);
    }

    /**
     * A published YouTube server with the given params.
     *
     * @param   array  $params  Server params to store.
     *
     * @return  int  Server ID.
     *
     * @since   __DEPLOY_VERSION__
     */
    private function insertServer(array $params): int
    {
        $row = (object) [
            'server_name' => 'OAuth Status Test YouTube',
            'published'   => 1,
            'access'      => 1,
            'type'        => 'youtube',
            'params'      => json_encode($params),
            'media'       => '{}',
        ];

        $this->db->insertObject('#__bsms_servers', $row);

        return (int) $this->db->insertid();
    }
}
