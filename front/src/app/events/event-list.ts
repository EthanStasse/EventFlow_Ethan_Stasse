import { HttpErrorResponse } from '@angular/common/http';
import { DatePipe, DecimalPipe } from '@angular/common';
import { Component, inject, signal } from '@angular/core';
import { ActivatedRoute } from '@angular/router';
import { forkJoin, map, Observable } from 'rxjs';
import { EventItem, EventService, RegistrationItem } from './event.service';

@Component({
  selector: 'app-event-list',
  imports: [DatePipe, DecimalPipe],
  template: `
    <h1>Événements à venir</h1>

    @if (error()) {
      <p class="error" role="alert">{{ error() }}</p>
    } @else if (events() === null) {
      <p>Chargement…</p>
    } @else {
      @if (actionError()) {
        <p class="error" role="alert">{{ actionError() }}</p>
      }
      @if (paymentMessage()) {
        <p role="status">{{ paymentMessage() }}</p>
      }
      <ul class="cards">
        @for (event of events(); track event.id) {
          <li class="card">
            <h2>{{ event.title }}</h2>
            <p>{{ event.startsAt | date: 'EEEE d MMMM y, HH:mm' }} · {{ event.location }}</p>
            <p class="muted">Jauge : {{ event.capacity }} places</p>
            <p class="muted">Places restantes : {{ event.remainingPlaces }}</p>
            <p class="muted">
              Prix :
              {{
                event.priceCents === 0
                  ? 'Gratuit'
                  : (event.priceCents / 100 | number: '1.2-2') + ' €'
              }}
            </p>
            <div class="statuses">
              @if (event.remainingPlaces === 0) {
                <span class="status status-complete">Complet</span>
              }
              @if (registeredEventIds().get(event.id)?.status === 'pending_payment') {
                <span class="status">Paiement en attente</span>
              } @else if (registeredEventIds().get(event.id)?.status === 'paid') {
                <span class="status status-registered">Payé</span>
              } @else if (
                registeredEventIds().get(event.id)?.status === 'expired' ||
                registeredEventIds().get(event.id)?.status === 'failed'
              ) {
                <span class="status">Paiement expiré ou échoué</span>
              } @else if (registeredEventIds().has(event.id)) {
                <span class="status status-registered">Inscrit</span>
              }
            </div>
            @if (
              registeredEventIds().has(event.id) &&
              !['pending_payment', 'paid', 'expired', 'failed'].includes(
                registeredEventIds().get(event.id)?.status ?? ''
              )
            ) {
              <button
                type="button"
                [disabled]="pendingEventIds().has(event.id)"
                (click)="toggleRegistration(event)"
              >
                Annuler
              </button>
            } @else if (
              event.remainingPlaces > 0 &&
              registeredEventIds().get(event.id)?.status !== 'pending_payment' &&
              registeredEventIds().get(event.id)?.status !== 'paid'
            ) {
              <button
                type="button"
                [disabled]="pendingEventIds().has(event.id)"
                (click)="toggleRegistration(event)"
              >
                {{ registeredEventIds().has(event.id) ? 'Réessayer le paiement' : "S'inscrire" }}
              </button>
            }
            @if (['confirmed', 'paid'].includes(registeredEventIds().get(event.id)?.status ?? '')) {
              <button
                type="button"
                [disabled]="downloadingTicketIds().has(event.id)"
                (click)="downloadTicket(event.id)"
              >
                Télécharger mon billet
              </button>
            }
          </li>
        } @empty {
          <li>Aucun événement pour le moment.</li>
        }
      </ul>
    }
  `,
})
export class EventList {
  protected readonly events = signal<EventItem[] | null>(null);
  protected readonly registeredEventIds = signal<
    ReadonlyMap<number, Pick<RegistrationItem, 'id' | 'status'>>
  >(new Map());
  protected readonly pendingEventIds = signal<ReadonlySet<number>>(new Set());
  protected readonly downloadingTicketIds = signal<ReadonlySet<number>>(new Set());
  protected readonly error = signal<string | null>(null);
  protected readonly actionError = signal<string | null>(null);
  protected readonly paymentMessage = signal<string | null>(null);
  private readonly eventService = inject(EventService);

  constructor() {
    const paymentStatus = inject(ActivatedRoute).snapshot.queryParamMap.get('payment');
    if (paymentStatus === 'success') {
      this.paymentMessage.set(
        'Retour de Stripe reçu. La confirmation sera affichée après vérification du paiement.',
      );
    } else if (paymentStatus === 'cancelled') {
      this.paymentMessage.set(
        'Paiement interrompu. Votre place reste réservée jusqu’à l’expiration de la session de paiement ; vous pourrez réessayer ensuite.',
      );
    }

    forkJoin({
      events: this.eventService.list(),
      registrations: this.eventService.myRegistrations(),
    }).subscribe({
      next: ({ events, registrations }) => {
        this.events.set(events);
        this.registeredEventIds.set(
          new Map(registrations.map(({ eventId, id, status }) => [eventId, { id, status }])),
        );
      },
      error: () =>
        this.error.set("Impossible de charger les événements. L'API est-elle démarrée ?"),
    });
  }

  protected toggleRegistration(event: EventItem): void {
    if (this.pendingEventIds().has(event.id)) {
      return;
    }

    const registration = this.registeredEventIds().get(event.id);
    this.setPending(event.id, true);
    this.actionError.set(null);

    const canRegister =
      registration === undefined || ['expired', 'failed'].includes(registration.status);
    const request: Observable<number | null> = canRegister
      ? this.eventService.register(event.id).pipe(
          map((created) => {
            if (created.checkoutUrl) {
              window.location.assign(created.checkoutUrl);
            }
            this.registeredEventIds.update((current) => {
              const next = new Map(current);
              next.set(event.id, { id: created.id, status: created.status });
              return next;
            });

            return created.id;
          }),
        )
      : this.eventService.cancelRegistration(registration.id).pipe(map((): null => null));

    request.subscribe({
      next: (createdRegistrationId) => {
        this.registeredEventIds.update((current) => {
          const next = new Map(current);
          if (createdRegistrationId === null) {
            next.delete(event.id);
          }
          return next;
        });
        this.events.update(
          (events) =>
            events?.map((item) =>
              item.id === event.id
                ? {
                    ...item,
                    remainingPlaces: Math.max(
                      0,
                      item.remainingPlaces + (createdRegistrationId === null ? 1 : -1),
                    ),
                  }
                : item,
            ) ?? null,
        );
        this.setPending(event.id, false);
      },
      error: (error: unknown) => {
        const detail = error instanceof HttpErrorResponse ? error.error?.detail : null;
        this.actionError.set(
          typeof detail === 'string' ? detail : "Impossible de modifier l'inscription. Réessaie.",
        );
        this.setPending(event.id, false);
      },
    });
  }

  protected downloadTicket(eventId: number): void {
    const registration = this.registeredEventIds().get(eventId);
    if (registration === undefined || this.downloadingTicketIds().has(eventId)) {
      return;
    }

    this.downloadingTicketIds.update((current) => {
      const next = new Set(current);
      next.add(eventId);
      return next;
    });
    this.actionError.set(null);

    this.eventService.downloadTicket(registration.id).subscribe({
      next: (pdf) => {
        const url = URL.createObjectURL(pdf);
        const anchor = document.createElement('a');
        anchor.href = url;
        anchor.download = `billet-${registration.id}.pdf`;
        anchor.click();
        URL.revokeObjectURL(url);
        this.setDownloadingTicket(eventId, false);
      },
      error: (error: unknown) => {
        this.actionError.set(
          error instanceof HttpErrorResponse && error.status === 404
            ? 'Ton billet n’est pas encore prêt (génération en cours). Réessaie dans un instant.'
            : 'Impossible de télécharger le billet. Réessaie.',
        );
        this.setDownloadingTicket(eventId, false);
      },
    });
  }

  private setDownloadingTicket(eventId: number, downloading: boolean): void {
    this.downloadingTicketIds.update((current) => {
      const next = new Set(current);
      if (downloading) {
        next.add(eventId);
      } else {
        next.delete(eventId);
      }
      return next;
    });
  }

  private setPending(eventId: number, pending: boolean): void {
    this.pendingEventIds.update((current) => {
      const next = new Set(current);
      if (pending) {
        next.add(eventId);
      } else {
        next.delete(eventId);
      }
      return next;
    });
  }
}
