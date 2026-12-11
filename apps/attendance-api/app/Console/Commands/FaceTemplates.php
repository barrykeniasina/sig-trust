<?php

namespace App\Console\Commands;

use App\Models\EmployeePhoto;
use App\Services\Faces\FaceService;
use Illuminate\Console\Command;

/** Compute face templates for approved photos that have none (run on every start). */
class FaceTemplates extends Command
{
    protected $signature = 'sig:face-templates {--all : recompute every approved photo}';

    protected $description = 'Compute face templates for approved employee photos';

    public function handle(FaceService $faces): int
    {
        $rows = EmployeePhoto::where('status', 'approved')->whereNotNull('image')
            ->when(! $this->option('all'), fn ($q) => $q->whereNull('face_model'))->get();
        $counts = ['found' => 0, 'not_found' => 0, 'unavailable' => 0];
        foreach ($rows as $photo) {
            $counts[$faces->refresh($photo)]++;
        }
        $this->info(sprintf('Face templates: %d computed, %d photos without a usable face, %d not reached the face service.',
            $counts['found'], $counts['not_found'], $counts['unavailable']));

        return self::SUCCESS;
    }
}
