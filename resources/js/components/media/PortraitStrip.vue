<template>
    <div class="cast-strip">
        <div class="cast-scroll grid snap-x snap-mandatory gap-4 overflow-x-auto pb-2">
            <slot />
        </div>
    </div>
</template>

<style scoped>
/* A tile is 130 px at least with a 1rem gap: n of them fit from 146n - 16 px. */
.cast-strip {
    container-type: inline-size;
}
.cast-scroll {
    --cast-columns: 2;
    grid-auto-flow: column;
    grid-auto-columns: calc((100% - (var(--cast-columns) - 1) * 1rem) / var(--cast-columns));
}
@container (min-width: 422px) {
    .cast-scroll {
        --cast-columns: 3;
    }
}
@container (min-width: 568px) {
    .cast-scroll {
        --cast-columns: 4;
    }
}
@container (min-width: 714px) {
    .cast-scroll {
        --cast-columns: 5;
    }
}
@container (min-width: 860px) {
    .cast-scroll {
        --cast-columns: 6;
    }
}
@container (min-width: 1006px) {
    .cast-scroll {
        --cast-columns: 7;
    }
}
@container (min-width: 1152px) {
    .cast-scroll {
        --cast-columns: 8;
    }
}
@container (min-width: 1298px) {
    .cast-scroll {
        --cast-columns: 9;
    }
}
@container (min-width: 1444px) {
    .cast-scroll {
        --cast-columns: 10;
    }
}
@container (min-width: 1590px) {
    .cast-scroll {
        --cast-columns: 11;
    }
}
@container (min-width: 1736px) {
    .cast-scroll {
        --cast-columns: 12;
    }
}
.cast-scroll::-webkit-scrollbar {
    height: 8px;
}
.cast-scroll::-webkit-scrollbar-track {
    background: transparent;
}
.cast-scroll::-webkit-scrollbar-thumb {
    background: var(--color-line);
    border-radius: 4px;
}
</style>
