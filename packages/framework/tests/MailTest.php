<?php
namespace Mortise\Tests;

use Mortise\Cli\TestRunner;
use Mortise\Runtime\Context;
use Mortise\Runtime\Saved;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

// A stand-in for PHPMailer is defined here, so each test has its own PHP.
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MailTest extends SiteTestCase
{
    private const CONFIG = "<?php return ['host' => 'smtp.test', 'username' => 'shop@site.test', 'password' => 'secret'];";

    protected function setUp(): void
    {
        parent::setUp();
        Context::$root = $this->root;
    }

    /** In the test itself: PHPUnit points the log elsewhere after setUp(). */
    private function log(): void
    {
        ini_set('error_log', "{$this->root}/errors.log");
    }

    private function phpmailer(string $send = 'return true;'): void
    {
        eval("namespace PHPMailer\\PHPMailer; class PHPMailer { const ENCRYPTION_STARTTLS = 'tls'; const ENCRYPTION_SMTPS = 'ssl';
            public static array \$sent = []; public \$Host, \$Port, \$SMTPAuth, \$Username, \$Password, \$SMTPSecure, \$Timeout, \$CharSet, \$Subject, \$Body;
            public array \$to = [], \$from = [], \$reply = []; public function __construct(bool \$throws = false) {} public function isSMTP() {}
            public function setFrom(\$a) { \$this->from[] = \$a; } public function addAddress(\$a) { \$this->to[] = \$a; } public function addReplyTo(\$a) { \$this->reply[] = \$a; }
            public function send() { self::\$sent[] = \$this; $send } }");
    }

    private function live(string $config = self::CONFIG): void
    {
        $this->write(['config/mail.php' => $config]);
        Context::$sends = true;
    }

    public function testDevelopingWritesTheMessageAndSendsNothing(): void
    {
        $this->phpmailer();
        $this->write(['config/mail.php' => self::CONFIG]);
        $this->assertTrue(\Mortise\mail('owner@site.test', 'New booking', "Ana\nTuesday", 'ana@b.pt'));
        [$line] = Saved::lines(Saved::file('outbox'));
        $this->assertSame(['owner@site.test', 'New booking', "Ana\nTuesday", 'ana@b.pt'], [$line['to'], $line['subject'], $line['text'], $line['replyTo']]);
        $this->assertSame([], \PHPMailer\PHPMailer\PHPMailer::$sent);
    }

    public function testALiveSiteSendsThroughPhpMailerWithEncryption(): void
    {
        $this->phpmailer();
        $this->live();
        $this->assertTrue(\Mortise\mail('owner@site.test', 'Reserva às 9', 'Olá', 'ana@b.pt'));
        [$sent] = \PHPMailer\PHPMailer\PHPMailer::$sent;
        $this->assertSame(['smtp.test', 587, 'tls', true, 'UTF-8'], [$sent->Host, $sent->Port, $sent->SMTPSecure, $sent->SMTPAuth, $sent->CharSet]);
        $this->assertSame([['shop@site.test'], ['owner@site.test'], ['ana@b.pt'], 'Reserva às 9', 'Olá'], [$sent->from, $sent->to, $sent->reply, $sent->Subject, $sent->Body]);
    }

    public function testPort465UsesTlsFromTheStart(): void
    {
        $this->phpmailer();
        $this->live("<?php return ['host' => 'h', 'port' => 465, 'username' => 'u@a.pt', 'password' => 'p', 'from' => 'shop@a.pt'];");
        \Mortise\mail('o@a.pt', 'S', 'T');
        [$sent] = \PHPMailer\PHPMailer\PHPMailer::$sent;
        $this->assertSame(['ssl', ['shop@a.pt']], [$sent->SMTPSecure, $sent->from]);
    }

    public function testAFailureIsLoggedAndDoesNotStopThePage(): void
    {
        $this->phpmailer("throw new \\RuntimeException('server said no');");
        $this->live();
        $this->log();
        $this->assertFalse(\Mortise\mail('o@a.pt', 'S', 'T'));
        $this->assertStringContainsString('server said no', file_get_contents("{$this->root}/errors.log"));
    }

    public function testSaysWhenItIsNotSetUp(): void
    {
        Context::$sends = true;
        $this->log();
        $this->assertFalse(\Mortise\mail('o@a.pt', 'S', 'T'));
        $this->assertStringContainsString('config/mail.php', file_get_contents("{$this->root}/errors.log"));
        $this->write(['config/mail.php' => self::CONFIG]);
        $this->assertFalse(\Mortise\mail('o@a.pt', 'S', 'T'));
        $this->assertStringContainsString('composer require phpmailer/phpmailer', file_get_contents("{$this->root}/errors.log"));
    }

    public function testRefusesLineBreaksAndBadAddresses(): void
    {
        $this->log();
        foreach ([["o@a.pt\r\nBcc: x@y.pt", 'S', null], ['o@a.pt', "S\nBcc: x@y.pt", null], ['o@a.pt', 'S', "a@b.pt\n"], ['nobody', 'S', null], ['o@a.pt', 'S', 'nobody']] as [$to, $subject, $reply]) {
            $this->assertFalse(\Mortise\mail($to, $subject, 'T', $reply));
        }
        $this->assertSame([], Saved::lines(Saved::file('outbox')));
    }

    public function testCheckWarnsWhenTheMailPasswordCouldBeCommitted(): void
    {
        $this->write(['config/mail.php' => self::CONFIG, '.gitignore' => "vendor/\n"]);
        $this->assertStringContainsString('W007', $this->command('check', '--json')[1]);
        $this->write(['.gitignore' => "/config/mail.php\n"]);
        $this->assertStringNotContainsString('W007', $this->command('check', '--json')[1]);
    }

    public function testATestCanExpectMailAndSendsNone(): void
    {
        $this->write([
            'config/mail.php' => self::CONFIG,
            'src/pages/index.mor' => "<Server>function submit(\\Mortise\\Http\\Request \$request) { \\Mortise\\mail('owner@site.test', 'New booking', \$request->input('name')); redirect('/'); } function head(Head \$head): void { \$head->title('T'); \$head->description('D'); }</Server>\n<form method=\"post\"><input name=\"name\" aria-label=\"Name\"><button>Send</button></form>",
            'tests/a.test' => "test \"sent\"\n visit \"/\"\n type \"Ana\" into \"Name\"\n click \"Send\"\n expect mail to \"owner@site.test\" with \"Ana\"\n expect mail to \"owner@site.test\" with \"booking\"\n\ntest \"none\"\n visit \"/\"\n expect mail to \"owner@site.test\" with \"Ana\"\n",
        ]);
        $failures = (new TestRunner($this->root))->run();
        $this->assertCount(1, $failures);
        $this->assertSame(10, $failures[0]->line);
        $this->assertStringContainsString('No mail', $failures[0]->message);
    }
}
