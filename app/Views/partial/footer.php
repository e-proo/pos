<?php

use App\Libraries\PosReleaseIdentity;
use Config\OSPOS;

$identity = PosReleaseIdentity::display(FCPATH, config('App')->application_version, config(OSPOS::class)->commit_sha1);

?>

            </div>
        </div>

        <div id="footer" dir="ltr" role="contentinfo">
            <div class="jumbotron push-spaces">
                <strong>
                    © 2010 - <?= date('Y') ?> ·
                    <a href="https://opensourcepos.org" target="_blank" rel="noopener noreferrer">opensourcepos.org</a> ·
                    <?= esc($identity['version']) ?> -
                    <a target="_blank" rel="noopener noreferrer" href="https://github.com/opensourcepos/opensourcepos/commit/<?= esc($identity['commit']) ?>">
                        <?= esc(substr($identity['commit'], 0, 6)); ?>
                    </a>
                </strong>
            </div>
        </div>
    </body>
</html>
