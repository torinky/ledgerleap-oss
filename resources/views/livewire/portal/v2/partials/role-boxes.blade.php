<ul class="space-y-2">
    @foreach ($list as $role)
        @include('livewire.portal.v2.partials.role-box', ['role' => $role])
    @endforeach
</ul>
