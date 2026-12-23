<?php

namespace ImapCleaner\Commands\ContinuousCleaner;

use ImapCleaner\Commands\ContinuousCleaner\StatsDB\Database;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;

class Account
{
    private array $allowed = [];
    private ?int $uidValidity = null;

    public function __construct(
        private AccountConfiguration $config,
        private Database $statsDB,
        private InputInterface $input,
        private OutputInterface $output
    ) {
    }

    public function getInfoForStatus(): array
    {
        return ['email' => $this->config->emailAddress, 'accountName' => $this->config->accountName];
    }

    public function doCleanup(StatusTracker $status, QuestionHelper $helper, bool $interactive, bool $dry): void
    {
        $config = $this->config;
        $status->updateStatus('loading rules');
        $lists = [];
        foreach (['white', 'gray', 'black'] as $color) {
            $lists[$color] = new MailAddressList($this->output, $dry);
            $lists[$color]->loadAddressesFromDirectory($config->{$color.'listDirectory'});
        }
        $status->updateStatus('connecting');
        $session = MailboxSession::open($config->server, $config->imapPort, $config->emailAddress, $config->password, $config->mailbox, $dry);
        try {
            $status->updateStatus('processing');
            $uids = $session->findUids(['UNSEEN', 'UNDELETED']);
            if (!$session->uidValidity || $session->uidValidity !== $this->uidValidity) {
                $this->allowed = [];
                $this->uidValidity = $session->uidValidity;
            }
            $this->allowed = array_intersect_key($this->allowed, array_flip($uids));
            $parser = new MailParseHelper();
            $handled = 0;
            foreach (array_reverse($uids) as $uid) {
                $status->updateStatus('processing');
                if (isset($this->allowed[$uid]) && $lists['white']->isAddressKnown($this->allowed[$uid])) {
                    continue;
                }
                $mail = null;
                try {
                    $mail = new MailInfo((object) $parser->parse_rfc822_headers($session->readHeader($uid)));
                } catch (MailParseException $e) {
                    $this->output->writeln("UID $uid: ".$e->getMessage().'. Sending to review.');
                }
                $decision = 'unknown';
                if ($mail) {
                    foreach ($lists as $color => $list) {
                        if ($list->isAddressKnown($mail->fromAddress())) {
                            $decision = $color;
                            break;
                        }
                    }
                    if ($decision === 'unknown' && $interactive) {
                        $decision = $this->ask($mail, $helper, $lists, $status);
                    }
                }
                $target = match ($decision) {
                    'white' => null,
                    'gray' => $config->graylistTargetFolder,
                    'black' => $config->spamTargetFolder,
                    default => $config->probablySpamTargetFolder,
                };
                $this->output->writeln(($dry ? 'Dry run: ' : '')."UID $uid: $decision".($target === null ? '' : " -> $target"));
                if (!$dry) {
                    if ($target !== null) {
                        $session->moveOne($uid, $target);
                    } else {
                        $this->allowed[$uid] = $mail->fromAddress();
                    }
                    $date = $mail?->dateTime() ?? new \DateTimeImmutable();
                    $key = $decision === 'unknown' ? 'mails_unknown' : 'mails_'.$decision.'listed';
                    $this->statsDB->incrementValue($key, $date, 1, $target === null ? $mail->uniqueIdentifier() : null);
                    $this->statsDB->incrementValue('mails_processed', $date);
                }
                if ($target !== null && ++$handled >= 200) {
                    break;
                }
            }
        } finally {
            $session->disconnect();
        }
    }

    private function ask(MailInfo $mail, QuestionHelper $helper, array $lists, StatusTracker $status): string
    {
        $address = $mail->fromAddress();
        $domain = substr($address, strrpos($address, '@') + 1);
        $choices = [];
        foreach (DomainRules::suggestions($domain) as $wildcard) {
            $choices["Blacklist wildcard domain $wildcard"] = ['black', $wildcard];
        }
        foreach (['black', 'gray', 'white'] as $color) {
            $label = ucfirst($color).'list';
            $choices["$label domain $domain"] = [$color, $domain];
            $choices["$label sender"] = [$color, null];
        }
        $choices['Move to Spam folder'] = ['black', false];
        $status->updateStatus('awaiting decision');
        $answer = $helper->ask($this->input, $this->output, new ChoiceQuestion("How should I handle $mail?", array_keys($choices)));
        $status->updateStatus('processing');
        if (!isset($choices[$answer])) {
            throw new \RuntimeException('No decision received');
        }
        [$color, $rule] = $choices[$answer];
        if ($rule === null) {
            $lists[$color]->addMailAddress($address, $mail->fromDisplayName());
        } elseif ($rule !== false) {
            $lists[$color]->addDomain($rule);
        }
        return $color;
    }
}
