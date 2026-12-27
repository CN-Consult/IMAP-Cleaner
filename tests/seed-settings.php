<?php

use ImapCleaner\Storage\AccountRepository;
use ImapCleaner\Storage\AccountSettings;
use ImapCleaner\Storage\AccountVault;
use ImapCleaner\Storage\SqliteStore;
use ImapCleaner\Worker\AccountConfiguration;

require __DIR__.'/../vendor/autoload.php';
if (getenv('IMAP_CLEANER_FIXTURE') !== '1' || getcwd() !== '/app') {
    throw new LogicException('Demo only');
}
$db = SqliteStore::open();
$vault = AccountVault::unlock($db, true);
$settings = new AccountSettings($db);
foreach (glob('/tmp/accounts/*.ini') as $path) {
    $config = AccountConfiguration::createFromConfig(parse_ini_file($path));
    $id = (new AccountRepository($db))->initialize($config);
    if ($db->query('SELECT 1 FROM account_settings WHERE account_id=?', [$id])->fetchColumn()) {
        continue;
    }
    $settings->change([
        'action' => 'save', 'name' => $config->accountName, 'email' => $config->emailAddress,
        'server' => $config->server, 'port' => $config->imapPort, 'password' => $config->password,
        'mailbox' => 'INBOX', 'review' => 'Review', 'spam' => 'Spam', 'gray' => 'Graylist', 'interval_seconds' => 20,
    ], $vault);
    $revision = $db->query('SELECT revision FROM account_settings WHERE account_id=?', [$id])->fetchColumn();
    $settings->change(['action' => 'mode', 'id' => $id, 'revision' => $revision, 'mode' => 'active'], $vault);
}
