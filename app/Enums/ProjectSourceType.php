<?php

namespace App\Enums;

enum ProjectSourceType: string
{
    case LocalDirectory = 'local_directory';
    case UploadedDirectory = 'uploaded_directory';
    case GitHubRepository = 'github_repository';
}
