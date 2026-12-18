<?php
namespace Deployer;
require 'recipe/laravel.php';
set('repository', 'git@github.com:manifest-multimedia/college.git');
set('branch', 'master');
set('keep_releases', 3);
set('bin/php', '/usr/bin/php8.5');
set('writable_mode', 'chmod');
set('writable_chmod_mode', '2775');
set('writable_chmod_recursive', false);
set('writable_use_sudo', false);
add('shared_dirs', ['public/images/logos']);
add('writable_dirs', ['public/images/logos']);
host('pnmtc')->setHostname('pnmtc-node1')->setRemoteUser('pnmtc')->setDeployPath('/var/www/college.pnmtc.edu.gh');
task('pnmtc:assets', function () {
    run('cd {{release_path}} && npm ci --no-audit --no-fund && npm run build');
});
task('pnmtc:queue', function () {
    run('cd {{deploy_path}}/current && {{bin/php}} artisan queue:restart');
});
task('pnmtc:permissions', function () {
    // Private application storage is managed by PHP-FPM, not the deployment user.
    // Prune before traversal; retain failures for all other runtime paths.
    run('find {{release_path}}/bootstrap/cache {{deploy_path}}/shared/storage -path {{deploy_path}}/shared/storage/app/private -prune -o -user pnmtc ! -type l -exec chgrp www-data {} + && find {{release_path}}/bootstrap/cache {{deploy_path}}/shared/storage -path {{deploy_path}}/shared/storage/app/private -prune -o -user pnmtc -type d -exec chmod g+rws {} + && find {{release_path}}/bootstrap/cache {{deploy_path}}/shared/storage -path {{deploy_path}}/shared/storage/app/private -prune -o -user pnmtc -type f -exec chmod g+rw {} +');
});
after('deploy:writable', 'pnmtc:permissions');
after('deploy:vendors', 'pnmtc:assets');
before('deploy:symlink', 'pnmtc:permissions');
after('deploy:symlink', 'pnmtc:queue');
after('deploy:failed', 'deploy:unlock');
