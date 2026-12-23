<?php

require_once __DIR__.'/TestMailbox.php';

if (getcwd() !== '/app' || realpath('data') !== '/state/data' || !is_file('/state/.seeded')) {
    throw new LogicException('Run this command inside the running Docker demo.');
}
$domain = 'shop-'.bin2hex(random_bytes(3)).'.test';
TestMailbox::deliver("sales@west.$domain", 'Summer offers', '-3 hours');
TestMailbox::deliver("sales@west.$domain", 'Weekend discount', '-2 hours');
TestMailbox::deliver("news@west.$domain", 'Weekly newsletter', '-1 hour');
TestMailbox::deliver("promo@east.$domain", 'Last chance');
echo "Added four test messages for *.$domain. Wait for the next scan.\n";
