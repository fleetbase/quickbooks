import Component from '@glimmer/component';
import { action } from '@ember/object';

/**
 * The button that sends a user to Intuit to connect, or to reconnect, a QuickBooks company.
 *
 * Ledger does the work: `@onConnect` asks the API for the consent address and sends the
 * browser there.
 */
export default class QuickBooksConnectButtonComponent extends Component {
    /** A connection that exists already is being connected again. */
    get isReconnect() {
        return ['needs_reconnect', 'disconnected'].includes(this.args.connection?.status);
    }

    /** Ledger's card draws its Reconnect beside Pause and Disconnect, smaller than a first Connect. */
    get size() {
        return this.args.connection?.status === 'needs_reconnect' ? 'xs' : 'sm';
    }

    get isDisabled() {
        return Boolean(this.args.disabled || this.args.isLoading);
    }

    @action connect() {
        if (this.isDisabled || typeof this.args.onConnect !== 'function') {
            return;
        }

        return this.args.onConnect();
    }
}
