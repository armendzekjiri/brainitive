<?php

namespace App\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;

/**
 * Tools (v1.56.0): small helpers that belong to the signed-in person, outside every workspace and project.
 * The list of tools is data in resources/js/components/tools/catalog.tsx; each tool has its own controller.
 */
class ToolController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Tools/Index');
    }
}
