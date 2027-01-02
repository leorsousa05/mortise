<?php
namespace Mortise\Tests;

use Mortise\Cli\TestRunner;

final class FormTest extends SiteTestCase
{
    private const CONTACT = <<<'MOR'
        <Server>
          function submit(Request $request)
          {
              if (!filter_var($request->input('email'), FILTER_VALIDATE_EMAIL)) {
                  invalid(['email' => 'Enter a valid email address.']);
              }
              $folder = \Mortise\root('storage');
              is_dir($folder) || mkdir($folder, 0700, true);
              file_put_contents("$folder/messages.jsonl", json_encode($request->post) . "\n", FILE_APPEND);
              redirect('/thanks');
          }
          function head(Head $head): void { $head->title('Contact'); $head->description('Write.'); }
        </Server>
        <h1>Contact</h1>
        <form method="post">
          <input type="hidden" name="from" value="contact">
          <label>Email <input type="email" name="email" value={$old['email'] ?? ''} required></label>
          {#if isset($errors['email'])}<p role="alert">{$errors['email']}</p>{/if}
          <label for="day">Day</label>
          <select id="day" name="day"><option value="1">Monday</option><option value="2">Tuesday</option></select>
          <label><input type="checkbox" name="news" value="yes"> News</label>
          <label>Seats <input type="radio" name="seats" value="one" checked> One</label>
          <label><input type="radio" name="seats" value="two"> Two</label>
          <label>Note <textarea name="note">none</textarea></label>
          <button>Send</button>
        </form>
        MOR;

    /** @return list<string> the messages of the failed tests */
    private function run_(string $test, array $files = []): array
    {
        $this->write($files + [
            'src/pages/index.mor' => self::HEAD . '<h1>Home</h1><a href="/contact">Write to us</a>',
            'src/pages/contact.mor' => self::CONTACT,
            'src/pages/thanks.mor' => self::HEAD . '<h1>Thank you</h1>',
            'tests/form.test' => $test,
        ]);

        return array_map(fn ($d) => "{$d->file}:{$d->line} {$d->message}", (new TestRunner($this->root))->run());
    }

    public function testAFormIsFilledSentAndFollowed(): void
    {
        $this->assertSame([], $this->run_(<<<'TEST'
            test "a message is sent"
              visit "/"
              click "Write to us"
              expect at "/contact"
              type "ana@example.com" into "Email"
              type "Tuesday" into "Day"
              click "News"
              click "Two"
              click "Send"
              expect at "/thanks"
              expect text "Thank you"

            test "a bad address is refused"
              visit "/contact"
              type "ana" into "Email"
              click "Send"
              expect at "/contact"
              expect text "Enter a valid email address."
            TEST));
    }

    public function testWhatIsSentAndThatRealDataIsNotTouched(): void
    {
        $this->write(['src/app/Spy.php' => '<?php', 'storage/messages.jsonl' => "real\n"]);
        $test = "test \"x\"\n visit \"/contact\"\n type \"ana@example.com\" into \"Email\"\n click \"Send\"\n";
        $this->assertSame([], $this->run_($test, ['src/pages/thanks.mor' => "<Server>dynamic; state string \$sent = ''; function load() { \$this->sent = file_get_contents(\\Mortise\\root('storage/messages.jsonl')); } function head(Head \$head): void { \$head->title('T'); \$head->description('D'); }</Server>\n<p>{\$sent}</p>", 'tests/form.test' => $test . ' expect text "contact"' . "\n"]));
        $this->assertSame("real\n", file_get_contents("{$this->root}/storage/messages.jsonl"));
        $this->assertSame([], glob("{$this->root}/.mortise/test-*"));
    }

    public function testEachTestStartsWithEmptyStorage(): void
    {
        $page = "<Server>dynamic; state int \$n = 0; function load() { \$f = \\Mortise\\root('storage/messages.jsonl'); \$this->n = is_file(\$f) ? count(file(\$f)) : 0; } function head(Head \$head): void { \$head->title('T'); \$head->description('D'); }</Server>\n<p>saved {\$n}</p>";
        $send = "test \"x\"\n visit \"/contact\"\n type \"ana@example.com\" into \"Email\"\n click \"Send\"\n expect text \"saved 1\"\n";
        $this->assertSame([], $this->run_($send . $send, ['src/pages/thanks.mor' => $page]));
    }

    public function testSaysWhatWentWrong(): void
    {
        $failures = $this->run_(<<<'TEST'
            test "a"
              visit "/nope"
            test "b"
              visit "/contact"
              expect at "/thanks"
            test "c"
              visit "/contact"
              type "x" into "Phone"
            test "d"
              visit "/contact"
              click "Buy"
            TEST);
        $this->assertCount(4, $failures);
        $this->assertStringContainsString('tests/form.test:2 "/nope" answers 404', $failures[0]);
        $this->assertStringContainsString('The page is "/contact"', $failures[1]);
        $this->assertStringContainsString('"Email"', $failures[2]);
        $this->assertStringContainsString('"Send"', $failures[3]);
    }

    public function testFollowsAddressesAsABrowserDoes(): void
    {
        $head = <<<'PHP'
function head(Head $head): void { $head->title('T'); $head->description('D'); }
PHP;
        $submit = <<<'PHP'
function submit(Request $request) { redirect('/shop/done'); }
PHP;
        $test = <<<'TEST'
test "x"
  visit "/shop/list"
  click "Top"
  expect at "/shop/list"
  click "Two"
  expect at "/shop/list?page=2"
  click "Menu"
  expect at "/menu.txt"
  visit "/shop/list"
  click "Send"
  expect at "/shop/done"
  visit "/shop/list"
  click "Other"
  expect at "/shop/done?mortise_extra=&q=1"
  visit "/shop/list"
  click "Here"
  expect at "/shop/done"
  visit "/shop/list"
  click "Up"
  expect at "/shop/done"
  visit "/shop/list"
  click "Find"
  expect at "/shop/done?a=1"
TEST;
        $failures = $this->run_($test, [
            'public/menu.txt' => 'soup',
            'src/pages/shop/done.mor' => "<Server>$head</Server>\n<p>done</p>",
            'src/pages/shop/list.mor' => "<Server>$head $submit</Server>\n"
                . '<a href="#main">Top</a> <a href="?page=2">Two</a> <a href="/menu.txt">Menu</a>'
                . '<form method="post" action="/shop/list/"><input type="hidden" name="q" value="1"><button>Send</button><button formmethod="get" formaction="done">Other</button></form>'
                . '<form method="post" action="#f"><button>Here</button></form><a href="../shop/./done">Up</a>'
                . '<form action="done#r"><input type="hidden" name="a" value="1"><button>Find</button></form>',
        ]);
        $this->assertSame([], $failures);
    }

    public function testABrokenSiteIsReportedOnce(): void
    {
        $failures = $this->run_("test \"a\"\n visit \"/\"\n\ntest \"b\"\n visit \"/\"\n", ['src/pages/index.mor' => '<Nope />']);
        $this->assertStringNotContainsString('mkdir', implode("\n", $failures));
    }

    public function testASiteThatDoesNotCompileSaysWhy(): void
    {
        $failures = $this->run_("test \"x\"\n visit \"/\"\n", ['src/pages/index.mor' => '<Nope />']);
        $this->assertStringStartsWith('src/pages/index.mor:1 ', $failures[0]);
    }

    public function testAnExceptionInSubmitFailsTheTestWithItsMessage(): void
    {
        $failures = $this->run_("test \"x\"\n visit \"/contact\"\n click \"Send\"\n", [
            'src/pages/contact.mor' => "<Server>function submit(\\Mortise\\Http\\Request \$request) { throw new \\RuntimeException('no disk'); } function head(Head \$head): void { \$head->title('C'); \$head->description('D'); }</Server>\n<form method=\"post\"><button>Send</button></form>",
        ]);
        $this->assertCount(1, $failures);
        $this->assertStringContainsString('no disk', $failures[0]);
    }
}
