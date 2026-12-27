<?php

use ImapCleaner\Classification\Classifier;
use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\RuleScope;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Decision\Decision;
use ImapCleaner\Decision\DecisionService;
use ImapCleaner\Imap\ImapClient;
use ImapCleaner\Mail\MailAddress;
use ImapCleaner\Mail\Message;
use ImapCleaner\Storage\RuleRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DecisionTest extends TestCase
{
    private function message(): Message
    {
        return new Message(new MailAddress('a@sub.shop.example.co.uk'), 'Test', 'Hello', new DateTimeImmutable());
    }

    public function testPriorityAcrossListsAndSpecificityWithinAList(): void
    {
        $sender = $this->message()->sender;
        $block = Rule::sender(Verdict::Spam, $sender);
        $gray = Rule::domain(Verdict::Gray, $sender->domain);
        $allow = Rule::domain(Verdict::Allow, '*.example.co.uk');
        $classifier = new Classifier([$block, $gray]);
        self::assertSame($gray, $classifier->match($sender));
        $classifier->add($allow);
        self::assertSame($allow, $classifier->match($sender));
        $specific = Rule::domain(Verdict::Allow, '*.shop.example.co.uk');
        $classifier->add($specific);
        self::assertSame($specific, $classifier->match($sender));
        self::assertNull($classifier->match(new MailAddress('a@example.co.uk')));
    }

    public static function choices(): iterable
    {
        yield 'broad wildcard' => ['black:*.example.co.uk', Verdict::Spam, RuleScope::Wildcard, 'example.co.uk', 'Spam'];
        yield 'narrow wildcard' => ['black:*.shop.example.co.uk', Verdict::Spam, RuleScope::Wildcard, 'shop.example.co.uk', 'Spam'];
        foreach (['black' => [Verdict::Spam, 'Spam'], 'gray' => [Verdict::Gray, 'Later'], 'white' => [Verdict::Allow, null]] as $list => [$verdict, $folder]) {
            yield "$list domain" => ["$list:domain", $verdict, RuleScope::Domain, 'sub.shop.example.co.uk', $folder];
            yield "$list sender" => ["$list:sender", $verdict, RuleScope::Sender, 'a@sub.shop.example.co.uk', $folder];
        }
        yield 'one-off spam' => ['spam:once', Verdict::Spam, null, null, 'Spam'];
        yield 'public suffix' => ['black:*.co.uk', Verdict::Spam, RuleScope::Wildcard, 'co.uk', 'Spam'];
    }

    public function testOptionsKeepTheOriginalOrder(): void
    {
        $ids = array_column(iterator_to_array(self::choices()), 0);
        self::assertSame($ids, array_keys(Decision::options($this->message()->sender)));
    }

    #[DataProvider('choices')]
    public function testApplyChoice(string $choice, Verdict $verdict, ?RuleScope $scope, ?string $value, ?string $folder): void
    {
        $mail = $this->message();
        foreach ([false, true] as $dry) {
            $client = $this->createMock(ImapClient::class);
            $client->expects($folder && !$dry ? $this->once() : $this->never())->method('moveOne')->with(7, $folder);
            $repo = $this->createMock(RuleRepository::class);
            $repo->method('all')->willReturn([]);
            $repo->expects($scope && !$dry ? $this->once() : $this->never())->method('save')
                ->with(self::callback(static fn (Rule $rule) => $rule->verdict === $verdict && $rule->scope === $scope && $rule->value === $value), 'Test');
            $service = new DecisionService($repo, 'Spam', 'Later', 'Pending', $dry);
            self::assertSame($verdict, $service->process($client, 7, $mail, $choice));
            self::assertSame($scope && !$dry ? $verdict : Verdict::Review, $service->classify($mail->sender));
        }
    }

    public function testCannotSubmitAnUnrelatedWildcard(): void
    {
        $client = $this->createMock(ImapClient::class);
        $client->expects($this->never())->method('moveOne');
        $repo = $this->createMock(RuleRepository::class);
        $repo->method('all')->willReturn([]);
        $repo->expects($this->never())->method('save');
        $service = new DecisionService($repo, 'Spam', 'Later', 'Pending', false);
        $this->expectException(InvalidArgumentException::class);
        $service->process($client, 7, $this->message(), 'black:*.com.au');
    }

    public function testUnknownAndMalformedMailGoToReviewWithoutLearning(): void
    {
        $client = $this->createMock(ImapClient::class);
        $client->expects($this->exactly(2))->method('moveOne')->with(self::anything(), 'Pending');
        $repo = $this->createMock(RuleRepository::class);
        $repo->method('all')->willReturn([]);
        $repo->expects($this->never())->method('save');
        $service = new DecisionService($repo, 'Spam', 'Later', 'Pending', false);
        self::assertSame(Verdict::Review, $service->process($client, 7, $this->message()));
        self::assertSame(Verdict::Review, $service->process($client, 8, null));
    }
}
