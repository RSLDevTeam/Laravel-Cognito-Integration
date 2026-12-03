<aside aria-label="Cognito setup" style="padding:1rem;border:1px solid #64748b;background:#f8fafc;color:#0f172a">
    <p>Cognito role setup needs review after installation or an update.</p>
    <a href="{{ route(config('cognito.routes.name_prefix').(($installer ?? false) ? 'setup' : 'role-setup')) }}" style="display:inline-block;padding:.6rem 1rem;background:#1d4ed8;color:white;border-radius:6px;text-decoration:none">Set up Cognito role mapping</a>
</aside>
