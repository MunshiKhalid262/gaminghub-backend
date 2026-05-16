<?php

namespace App\Constants;

use Predis\Command\Redis\PUBLISH;

class Role
{
    const SUPER_ADMIN = 'Super Admin';
    const ADMIN = 'Admin';
    const USER = 'User';
    const INFLUENCER = 'Influencer';
    const AUTHOR = 'Author';
    const CREATOR = 'Creator';
    const PODCAST_CREATOR = 'Podcast Creator';
    const PUBLISHER = 'Publisher';
}
