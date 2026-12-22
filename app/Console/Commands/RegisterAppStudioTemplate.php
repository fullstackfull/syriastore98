<?php

namespace App\Console\Commands;

use App\Models\AppStudioTemplateVersion;
use App\Services\AppStudio\WhiteLabelTemplate;
use Illuminate\Console\Command;

/**
 * Phase 07 App Builder — record the bundled template (`mobile/white-label`) in the version registry.
 *
 * It registers a DRAFT and nothing else: a draft cannot be built, so publishing the version to
 * merchants stays the operator's own decision. A version already published with another tree is
 * refused (I-6): a changed template is a new version.
 */
class RegisterAppStudioTemplate extends Command
{
    protected $signature = 'app-studio:register-template';

    protected $description = 'Register the bundled white-label app template as a draft version (Phase 07).';

    public function handle(WhiteLabelTemplate $template): int
    {
        $identity = $template->bundled();
        if ($identity === null) {
            $this->error('mobile/white-label/template-identity.json is missing or not valid.');

            return self::FAILURE;
        }

        $key = ['template_id' => $identity['template_id'], 'version' => $identity['template_version']];
        $version = AppStudioTemplateVersion::firstOrNew($key);
        $label = "{$key['template_id']} {$key['version']}";

        if ($version->exists && $version->tree_sha256 === $identity['tree_sha256'] && $version->generator_version === $identity['generator_version']) {
            $this->info("{$label} is already registered ({$version->status}).");

            return self::SUCCESS;
        }
        if ($version->exists && $version->status !== AppStudioTemplateVersion::STATUS_DRAFT) {
            $this->error("{$label} is already {$version->status} with a different source tree. Raise template_version instead.");

            return self::FAILURE;
        }

        $version->fill([
            'status' => AppStudioTemplateVersion::STATUS_DRAFT,
            'tree_sha256' => $identity['tree_sha256'],
            'generator_version' => $identity['generator_version'],
            'manifest_schemas' => $identity['manifest_schemas'] ?? [1],
            'toolchain' => $identity['toolchain'] ?? [],
        ])->save();
        $this->info("{$label} registered as a draft. It cannot be built until an operator publishes it.");

        return self::SUCCESS;
    }
}
