<ul class="grid gap-1 text-sm sm:grid-cols-2">
    @foreach ($can as $label)
        <li class="flex items-start gap-1.5"><x-mary-icon name="o-check" class="mt-0.5 h-4 w-4 flex-none text-success" />{{ $label }}</li>
    @endforeach
</ul>
