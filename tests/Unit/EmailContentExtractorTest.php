<?php

namespace Tests\Unit;

use App\Services\Mail\EmailContentExtractor;
use PHPUnit\Framework\TestCase;

class EmailContentExtractorTest extends TestCase
{
    public function test_gmail_replies_are_split_at_the_gmail_quote(): void
    {
        $html = '<div dir="ltr">Bijgaand de tekeningen.<br><br>Groet, Sanne</div><br>'
            .'<div class="gmail_quote"><div dir="ltr" class="gmail_attr">On Tue, 29 Sep 2026 at 14:12, Tom Bakker &lt;tom.bakker@haarlem.nl&gt; wrote:<br></div>'
            .'<blockquote class="gmail_quote"><div dir="ltr">Graag ontvangen wij nog de situatietekening.</div><br>'
            .'<div class="gmail_quote"><div class="gmail_attr">On Wed, 23 Sep 2026 at 10:05, Sanne de Vries &lt;sanne@noordkade.nl&gt; wrote:<br></div>'
            .'<blockquote class="gmail_quote">Ik vraag ze op bij de architect.</blockquote></div></blockquote></div>';

        $result = (new EmailContentExtractor)->extract($html, null);

        $this->assertSame("Bijgaand de tekeningen.\n\nGroet, Sanne", $result['content_text']);
        $this->assertStringNotContainsString('situatietekening', (string) $result['content_html']);
        $this->assertCount(2, $result['quotes']);
        $this->assertSame([
            'text' => 'Graag ontvangen wij nog de situatietekening.',
            'name' => 'Tom Bakker',
            'email' => 'tom.bakker@haarlem.nl',
            'date' => '2026-09-29T14:12:00+00:00',
            'date_text' => 'Tue, 29 Sep 2026 at 14:12',
        ], $result['quotes'][0]);
        $this->assertSame('Sanne de Vries', $result['quotes'][1]['name']);
        $this->assertSame('Ik vraag ze op bij de architect.', $result['quotes'][1]['text']);
    }

    public function test_a_stale_charset_in_the_markup_does_not_garble_the_text(): void
    {
        // Outlook for iOS declares Windows-1252 while the body arrives as UTF-8.
        $html = '<html><head><meta http-equiv="Content-Type" content="text/html; charset=Windows-1252"></head>'
            .'<body><div>Hier de kern:</div><ul><li>Dwing TLS 1.2+ af – ook intern.</li><li>Gebruik certificaten van een vertrouwde CA.</li></ul></body></html>';

        $text = (string) (new EmailContentExtractor)->extract($html, null)['content_text'];

        $this->assertStringContainsString('• Dwing TLS 1.2+ af – ook intern.', $text);
        $this->assertStringNotContainsString('â€', $text);
    }

    public function test_dutch_gmail_attribution_lines_are_understood(): void
    {
        $html = '<div>Prima!</div><div class="gmail_quote"><div class="gmail_attr">Op di 29 sep 2026 om 14:12 schreef Tom Bakker &lt;tom@haarlem.nl&gt;:<br></div>'
            .'<blockquote class="gmail_quote">Kan het vrijdag?</blockquote></div>';

        $quote = (new EmailContentExtractor)->extract($html, null)['quotes'][0];

        $this->assertSame('Tom Bakker', $quote['name']);
        $this->assertSame('tom@haarlem.nl', $quote['email']);
        $this->assertSame('di 29 sep 2026 om 14:12', $quote['date_text']);
    }

    public function test_apple_mail_and_spark_quotes_are_split_level_by_level(): void
    {
        // As stored from Spark: each level a messageReplySection with a cite blockquote.
        $html = '<html><body><div name="messageBodySection"><div><span style="font-family:Arial;">Yes, het werkt!</span></div></div>'
            .'<div name="messageReplySection">On 1 Oct 2026 at 13:24 +0200, Roger Meijer &lt;rogermeijer@gmail.com&gt;, wrote:<br />'
            .'<blockquote type="cite"><div name="messageBodySection"><div>5 keer dan?</div></div>'
            .'<div name="messageReplySection">On 1 Oct 2026 at 13:20 +0200, Roger Meijer &lt;rogermeijer@gmail.com&gt;, wrote:<br />'
            .'<blockquote type="cite"><div name="messageBodySection"><div>Toch 4x</div></div></blockquote></div>'
            .'</blockquote></div></body></html>';

        $result = (new EmailContentExtractor)->extract($html, null);

        $this->assertSame('Yes, het werkt!', $result['content_text']);
        $this->assertSame(['5 keer dan?', 'Toch 4x'], array_column($result['quotes'], 'text'));
        $this->assertSame('2026-10-01T11:24:00+00:00', $result['quotes'][0]['date']);
        $this->assertSame('rogermeijer@gmail.com', $result['quotes'][0]['email']);
    }

    public function test_an_attribution_line_outside_the_blockquote_is_removed_from_the_content(): void
    {
        $html = '<div>Akkoord.</div><div><br></div><div>On 29 Sep 2026, at 14:12, Lotte Hendriks &lt;lotte@studio.nl&gt; wrote:</div>'
            .'<blockquote type="cite"><div>RAL 7016 voor de gevel?</div></blockquote>';

        $result = (new EmailContentExtractor)->extract($html, null);

        $this->assertSame('Akkoord.', $result['content_text']);
        $this->assertSame('Lotte Hendriks', $result['quotes'][0]['name']);
        $this->assertSame('RAL 7016 voor de gevel?', $result['quotes'][0]['text']);
    }

    public function test_outlook_replies_are_split_at_the_reply_header(): void
    {
        $html = '<div>Ontvangen, dank.</div><hr>'
            .'<div id="divRplyFwdMsg"><b>From:</b> Tom Bakker &lt;tom@haarlem.nl&gt;<br><b>Sent:</b> Tuesday, September 29, 2026 2:12 PM<br>'
            .'<b>To:</b> Sanne &lt;sanne@noordkade.nl&gt;<br><b>Subject:</b> Vergunning</div>'
            .'<div>Graag uiterlijk 3 oktober.</div>';

        $result = (new EmailContentExtractor)->extract($html, null);

        $this->assertSame('Ontvangen, dank.', $result['content_text']);
        $this->assertSame('Tom Bakker', $result['quotes'][0]['name']);
        $this->assertSame('tom@haarlem.nl', $result['quotes'][0]['email']);
        $this->assertSame('2026-09-29T14:12:00+00:00', $result['quotes'][0]['date']);
        $this->assertSame('Graag uiterlijk 3 oktober.', $result['quotes'][0]['text']);
    }

    public function test_plain_text_mail_is_split_on_attribution_and_quote_markers(): void
    {
        $text = "Prima, tot vrijdag.\n\nOn 29 Sep 2026, at 14:12, Tom Bakker <tom@haarlem.nl> wrote:\n> Kan het vrijdag?\n>\n> On 28 Sep 2026, at 09:00, Sanne <sanne@noordkade.nl> wrote:\n>> Wanneer kom je langs?";

        $result = (new EmailContentExtractor)->extract(null, $text);

        $this->assertNull($result['content_html']);
        $this->assertSame('Prima, tot vrijdag.', $result['content_text']);
        $this->assertSame(['Kan het vrijdag?', 'Wanneer kom je langs?'], array_column($result['quotes'], 'text'));
        $this->assertSame(['Tom Bakker', 'Sanne'], array_column($result['quotes'], 'name'));
    }

    public function test_content_html_is_sanitised(): void
    {
        $html = '<p style="color:red" onclick="steal()">Hallo <a href="javascript:alert(1)">klik</a> '
            .'<a href="https://haarlem.nl">site</a></p><img src="https://tracker.example/p.gif"><script>alert(1)</script>';

        $content = (string) (new EmailContentExtractor)->extract($html, null)['content_html'];

        $this->assertStringNotContainsString('onclick', $content);
        $this->assertStringNotContainsString('style=', $content);
        $this->assertStringNotContainsString('javascript:', $content);
        $this->assertStringNotContainsString('<img', $content);
        $this->assertStringNotContainsString('<script', $content);
        $this->assertStringContainsString('href="https://haarlem.nl"', $content);
        $this->assertStringContainsString('target="_blank"', $content);
    }

    public function test_only_images_the_mail_carries_itself_are_kept(): void
    {
        $content = (string) (new EmailContentExtractor)->extract(
            '<p>Zie het plaatje.</p><img src="cid:plan@noordkade" width="72" alt="Plan" onerror="steal()"><img src="https://tracker.example/p.gif" alt="Pixel"><img src="data:image/svg+xml;base64,AAAA"><img src="/lokaal.png"><img src="https://embedded.invalid/x"><video src="https://tracker.example/v.mp4"></video>',
            null,
        )['content_html'];

        $this->assertSame(1, substr_count($content, '<img'));
        $this->assertStringContainsString('<img src="cid:plan%40noordkade" width="72" alt="Plan"', $content);
        $this->assertStringNotContainsString('tracker.example', $content);
        $this->assertStringNotContainsString('onerror', $content);
    }

    public function test_a_mail_that_is_only_a_picture_is_shown(): void
    {
        $result = (new EmailContentExtractor)->extract('<div><img src="cid:foto"></div>', null);

        $this->assertStringContainsString('cid:foto', (string) $result['content_html']);
        $this->assertNull($result['content_text']);
    }

    public function test_a_mail_with_a_layout_keeps_it_but_runs_and_loads_nothing(): void
    {
        $layout = (string) (new EmailContentExtractor)->layout(
            '<html><head><style>.k{color:#757575;background:url(https://tracker.example/a.png)}@import "https://tracker.example/b.css";</style></head>'
            .'<body style="background-color:#fafafa"><table bgcolor="#eeeeee" width="560"><tr><td class="k" style="padding:24px;background-image:url(\'https://tracker.example/c.png\')" onclick="steal()">Hallo</td></tr></table>'
            .'<script>steal()</script><iframe src="https://tracker.example"></iframe><form action="https://tracker.example"><input name="x"></form>'
            .'<img src="https://tracker.example/p.gif"><img src="cid:icon.png" width="72"><a href="javascript:steal()">klik</a></body></html>',
        );

        foreach (['<style>.k{color:#757575', 'bgcolor="#eeeeee"', 'padding:24px', 'background-color:#fafafa', 'width="560"', 'src="cid:icon.png"', 'Hallo'] as $kept) {
            $this->assertStringContainsString($kept, $layout);
        }

        foreach (['tracker.example', 'steal', '<script', '<iframe', '<form', '<input', 'javascript:', 'onclick', '@import'] as $gone) {
            $this->assertStringNotContainsString($gone, $layout);
        }
    }

    public function test_styles_cannot_break_out_of_their_element(): void
    {
        $layout = (string) (new EmailContentExtractor)->layout('<style>a{content:"<img src=x onerror=steal()>"}</style><table><tr><td>x</td></tr></table>');

        $this->assertStringNotContainsString('<img', $layout);
        $this->assertSame(1, substr_count($layout, '</style>'));
    }

    public function test_a_plain_mail_has_no_layout_and_quotes_stay_out_of_one(): void
    {
        $extractor = new EmailContentExtractor;

        $this->assertNull($extractor->layout('<div style="font-family:Arial">Gewoon een antwoord.</div>'));
        $this->assertNull($extractor->layout(null));
        // Only the quoted mail had one.
        $this->assertNull($extractor->layout('<div>Prima.</div><blockquote type="cite"><table><tr><td>Nieuwsbrief</td></tr></table></blockquote>'));
        $this->assertStringNotContainsString('Eerder', (string) $extractor->layout('<table><tr><td>Nu</td></tr></table><blockquote type="cite">Eerder</blockquote>'));
    }

    public function test_addresses_in_the_text_become_links(): void
    {
        $content = (string) (new EmailContentExtractor)->extract('<p>Zie https://haarlem.nl/a?b=1&amp;c=2. En <a href="https://x.nl">https://x.nl</a></p>', null)['content_html'];

        $this->assertStringContainsString('<a href="https://haarlem.nl/a?b&#61;1&amp;c&#61;2"', $content);
        $this->assertSame(2, substr_count($content, '<a '));
        $this->assertStringContainsString('</a>. En', $content);
    }

    public function test_mail_without_a_quote_keeps_all_its_content(): void
    {
        $result = (new EmailContentExtractor)->extract('<p>Eerste bericht.</p><ul><li>een</li><li>twee</li><li>drie</li></ul>', null);

        $this->assertSame("Eerste bericht.\n\n• een\n• twee\n• drie", $result['content_text']);
        $this->assertSame([], $result['quotes']);
    }
}
