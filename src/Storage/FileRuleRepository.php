<?php

namespace ImapCleaner\Storage;

use ImapCleaner\Classification\Rule;
use ImapCleaner\Classification\RuleScope;
use ImapCleaner\Classification\Verdict;
use ImapCleaner\Mail\MailAddress;

final class FileRuleRepository implements RuleRepository
{
    private array $directories;

    public function __construct(string $white, string $gray, string $black)
    {
        $this->directories = [
            Verdict::Allow->value => $white,
            Verdict::Gray->value => $gray,
            Verdict::Spam->value => $black,
        ];
    }

    public function all(): iterable
    {
        foreach ($this->entries() as [$rule]) {
            yield $rule;
        }
    }

    /** @return iterable<array{Rule,string,string}> */
    public function entries(): iterable
    {
        $lines = new ListReader();
        $contacts = new VcfReader();
        foreach ($this->directories as $color => $directory) {
            if (!is_dir($directory) || !is_readable($directory)) {
                throw new \RuntimeException("Cannot read rule directory $directory");
            }
            $verdict = Verdict::from($color);
            $files = glob($directory.'/*.*');
            if ($files === false) {
                throw new \RuntimeException("Cannot list rule directory $directory");
            }
            foreach ($files as $file) {
                $extension = pathinfo($file, PATHINFO_EXTENSION);
                $reader = match ($extension) {
                    'domains', 'list', 'globs' => $lines,
                    'vcf' => $contacts,
                    default => null,
                };
                if (!$reader) {
                    continue;
                }
                foreach ($reader->readAddressesFrom($file) as $entry => $name) {
                    try {
                        if ($extension === 'globs') {
                            $rule = Rule::glob($verdict, $entry);
                        } elseif ($extension === 'domains') {
                            if (!str_starts_with($entry, '@') && !str_starts_with($entry, '*')) {
                                continue;
                            }
                            $rule = Rule::domain($verdict, $entry);
                        } else {
                            $rule = Rule::sender($verdict, new MailAddress($entry));
                        }
                    } catch (\InvalidArgumentException) {
                        error_log('Ignoring invalid rule in '.basename($file));
                        continue;
                    }
                    $kind = match (true) {
                        $extension === 'vcf' => 'vcf',
                        in_array(basename($file), ['dynamic.list', 'dynamic.domains'], true) => 'dynamic',
                        default => 'manual',
                    };
                    yield [$rule, $extension === 'domains' ? '' : (string) $name, $kind.':'.basename($file)];
                }
            }
        }
    }

    public function save(Rule $rule, string $displayName): void
    {
        $directory = $this->directories[$rule->verdict->value];
        $name = str_replace(["\r", "\n"], ' ', $displayName ?: $rule->value);
        [$suffix, $value] = match ($rule->scope) {
            RuleScope::Sender => ['list', $rule->value.'='.$name],
            RuleScope::Domain => ['domains', '@'.$rule->value],
            RuleScope::AddressGlob, RuleScope::DomainGlob => ['globs', $rule->value],
            RuleScope::Wildcard => ['domains', '*.'.$rule->value],
        };
        $line = "\n".$value;
        if (file_put_contents("$directory/dynamic.$suffix", $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
            throw new \RuntimeException('Failed to persist rule');
        }
    }
}
