<!-- Phone-width frame for the walk-in queue pages. -->
<template>
  <div class="flex min-h-screen flex-col bg-canvas text-slate-800">
    <header class="border-b border-slate-200 bg-white">
      <div class="mx-auto flex max-w-md items-center gap-3 px-4 py-3">
        <img src="/images/atlas-mark.png" alt="" class="h-8 w-8" />
        <div class="min-w-0">
          <p class="text-sm font-bold text-slate-900">Registrar Queue</p>
          <p class="text-xs text-slate-500">PSHS Caraga Region Campus</p>
        </div>
      </div>
    </header>
    <main class="mx-auto flex w-full max-w-md flex-1 flex-col gap-3 p-4">
      <slot />
    </main>
  </div>
</template>
