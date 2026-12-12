// SPDX-License-Identifier: MIT
pragma solidity ^0.8.20;

/**
 * @title GovernanceYield
 * @dev ERC20 governance token with two on-transfer taxes:
 *      - governanceTax: sent to treasuryWallet for DAO operations
 *      - yieldTax:      distributed proportionally to all holders (RFI pattern)
 *
 *      Includes lightweight on-chain governance: holders can create proposals
 *      and vote (yes/no) weighted by their token balance. Proposals are
 *      informational — execution is off-chain / manual.
 *
 * Constructor args (as sent by deployment-manager.js prepareConstructorArgs):
 *   name           - token name
 *   symbol         - token symbol
 *   totalSupply    - total supply in wei (18 decimals)
 *   governanceTax  - basis points (e.g. 100 = 1.0%)
 *   yieldTax       - basis points (e.g. 200 = 2.0%)
 *   treasuryWallet - address (or zero → deployer)
 *   stakingWallet  - address (or zero → deployer); receives snapshot of votes
 */
contract GovernanceYield {

    // ─── ERC20 metadata ──────────────────────────────────────────────────────
    string  public name;
    string  public symbol;
    uint8   public constant decimals = 18;

    // ─── Ownership ────────────────────────────────────────────────────────────
    address public owner;

    // ─── Tax config (basis points: 10 000 = 100%) ────────────────────────────
    uint256 public governanceTax;
    uint256 public yieldTax;
    address public treasuryWallet;
    address public stakingWallet;

    // ─── RFI internals (for yield distribution) ───────────────────────────────
    uint256 private constant _MAX   = type(uint256).max;
    uint256 private _tTotal;
    uint256 private _rTotal;
    uint256 private _tYieldTotal;

    mapping(address => uint256) private _rOwned;
    mapping(address => uint256) private _tOwned;
    mapping(address => bool)    private _isExcluded;
    address[] private _excluded;

    mapping(address => mapping(address => uint256)) private _allowances;

    // ─── Governance ───────────────────────────────────────────────────────────
    struct Proposal {
        uint256 id;
        address proposer;
        string  description;
        uint256 votesFor;
        uint256 votesAgainst;
        uint256 createdAt;
        bool    closed;
    }

    uint256 public proposalCount;
    mapping(uint256 => Proposal) public proposals;
    // proposalId => voter => hasVoted
    mapping(uint256 => mapping(address => bool)) public hasVoted;

    // ─── Events ───────────────────────────────────────────────────────────────
    event Transfer(address indexed from, address indexed to, uint256 value);
    event Approval(address indexed owner, address indexed spender, uint256 value);
    event OwnershipTransferred(address indexed previousOwner, address indexed newOwner);
    event ProposalCreated(uint256 indexed id, address indexed proposer, string description);
    event VoteCast(uint256 indexed proposalId, address indexed voter, bool support, uint256 weight);
    event ProposalClosed(uint256 indexed proposalId, uint256 votesFor, uint256 votesAgainst);

    // ─── Modifiers ────────────────────────────────────────────────────────────
    modifier onlyOwner() {
        require(msg.sender == owner, "GovernanceYield: caller is not the owner");
        _;
    }

    // ─── Constructor ──────────────────────────────────────────────────────────
    constructor(
        string  memory _name,
        string  memory _symbol,
        uint256 _initialSupply,
        uint256 _governanceTax,
        uint256 _yieldTax,
        address _treasuryWallet,
        address _stakingWallet
    ) {
        require(_governanceTax + _yieldTax <= 2500, "GovernanceYield: total tax exceeds 25%");
        require(_initialSupply > 0, "GovernanceYield: supply must be > 0");

        name           = _name;
        symbol         = _symbol;
        owner          = msg.sender;
        governanceTax  = _governanceTax;
        yieldTax       = _yieldTax;
        treasuryWallet = (_treasuryWallet != address(0)) ? _treasuryWallet : msg.sender;
        stakingWallet  = (_stakingWallet  != address(0)) ? _stakingWallet  : msg.sender;

        _tTotal = _initialSupply;
        _rTotal = (_MAX - (_MAX % _tTotal));
        _rOwned[msg.sender] = _rTotal;
        emit Transfer(address(0), msg.sender, _tTotal);
    }

    // ─── ERC20 view functions ─────────────────────────────────────────────────
    function totalSupply() public view returns (uint256) { return _tTotal; }

    function balanceOf(address account) public view returns (uint256) {
        if (_isExcluded[account]) return _tOwned[account];
        return _tokenFromReflection(_rOwned[account]);
    }

    function allowance(address _owner, address spender) public view returns (uint256) {
        return _allowances[_owner][spender];
    }

    // ─── ERC20 write functions ────────────────────────────────────────────────
    function approve(address spender, uint256 amount) public returns (bool) {
        _approve(msg.sender, spender, amount);
        return true;
    }

    function transfer(address recipient, uint256 amount) public returns (bool) {
        _transfer(msg.sender, recipient, amount);
        return true;
    }

    function transferFrom(address sender, address recipient, uint256 amount) public returns (bool) {
        _transfer(sender, recipient, amount);
        require(_allowances[sender][msg.sender] >= amount, "GovernanceYield: transfer amount exceeds allowance");
        _approve(sender, msg.sender, _allowances[sender][msg.sender] - amount);
        return true;
    }

    // ─── Governance functions ────────────────────────────────────────────────
    // Any token holder can create a proposal.
    function createProposal(string calldata description) external returns (uint256) {
        require(balanceOf(msg.sender) > 0, "GovernanceYield: must hold tokens to propose");
        proposalCount++;
        proposals[proposalCount] = Proposal({
            id:           proposalCount,
            proposer:     msg.sender,
            description:  description,
            votesFor:     0,
            votesAgainst: 0,
            createdAt:    block.timestamp,
            closed:       false
        });
        emit ProposalCreated(proposalCount, msg.sender, description);
        return proposalCount;
    }

    // Vote on an open proposal; weight = current token balance.
    function vote(uint256 proposalId, bool support) external {
        require(proposalId > 0 && proposalId <= proposalCount, "GovernanceYield: invalid proposal");
        Proposal storage prop = proposals[proposalId];
        require(!prop.closed, "GovernanceYield: proposal is closed");
        require(!hasVoted[proposalId][msg.sender], "GovernanceYield: already voted");
        uint256 weight = balanceOf(msg.sender);
        require(weight > 0, "GovernanceYield: no voting weight");

        hasVoted[proposalId][msg.sender] = true;
        if (support) { prop.votesFor     += weight; }
        else          { prop.votesAgainst += weight; }
        emit VoteCast(proposalId, msg.sender, support, weight);
    }

    // Owner closes a proposal (voting window ended).
    function closeProposal(uint256 proposalId) external onlyOwner {
        Proposal storage prop = proposals[proposalId];
        require(!prop.closed, "GovernanceYield: already closed");
        prop.closed = true;
        emit ProposalClosed(proposalId, prop.votesFor, prop.votesAgainst);
    }

    // ─── Mint / Burn (owner only) ─────────────────────────────────────────────
    function mint(address to, uint256 tAmount) external onlyOwner {
        require(to != address(0), "GovernanceYield: mint to zero address");
        uint256 rAmount = tAmount * _getRate();
        _rOwned[to] += rAmount;
        _tTotal     += tAmount;
        _rTotal     += rAmount;
        emit Transfer(address(0), to, tAmount);
    }

    function burn(address from, uint256 tAmount) external onlyOwner {
        require(balanceOf(from) >= tAmount, "GovernanceYield: burn exceeds balance");
        uint256 rAmount = tAmount * _getRate();
        _rOwned[from] -= rAmount;
        _tTotal       -= tAmount;
        _rTotal       -= rAmount;
        emit Transfer(from, address(0), tAmount);
    }

    // ─── Owner admin ──────────────────────────────────────────────────────────
    function transferOwnership(address newOwner) external onlyOwner {
        require(newOwner != address(0), "GovernanceYield: new owner is zero address");
        emit OwnershipTransferred(owner, newOwner);
        owner = newOwner;
    }

    function setWallets(address _treasuryWallet, address _stakingWallet) external onlyOwner {
        require(_treasuryWallet != address(0) && _stakingWallet != address(0), "GovernanceYield: zero address");
        treasuryWallet = _treasuryWallet;
        stakingWallet  = _stakingWallet;
    }

    function setTaxes(uint256 _governanceTax, uint256 _yieldTax) external onlyOwner {
        require(_governanceTax + _yieldTax <= 2500, "GovernanceYield: total tax exceeds 25%");
        governanceTax = _governanceTax;
        yieldTax      = _yieldTax;
    }

    function excludeFromReward(address account) external onlyOwner {
        require(!_isExcluded[account], "GovernanceYield: already excluded");
        if (_rOwned[account] > 0) _tOwned[account] = _tokenFromReflection(_rOwned[account]);
        _isExcluded[account] = true;
        _excluded.push(account);
    }

    // ─── Reflection helper ────────────────────────────────────────────────────
    function totalYieldDistributed() external view returns (uint256) { return _tYieldTotal; }

    // ─── Internal ─────────────────────────────────────────────────────────────
    function _approve(address _owner, address spender, uint256 amount) private {
        require(_owner  != address(0), "GovernanceYield: approve from zero address");
        require(spender != address(0), "GovernanceYield: approve to zero address");
        _allowances[_owner][spender] = amount;
        emit Approval(_owner, spender, amount);
    }

    function _transfer(address from, address to, uint256 tAmount) private {
        require(from != address(0), "GovernanceYield: transfer from zero address");
        require(to   != address(0), "GovernanceYield: transfer to zero address");
        require(tAmount > 0,        "GovernanceYield: amount must be > 0");
        require(balanceOf(from) >= tAmount, "GovernanceYield: transfer exceeds balance");

        uint256 tGov      = (tAmount * governanceTax) / 10000;
        uint256 tYield    = (tAmount * yieldTax)      / 10000;
        uint256 tTransfer = tAmount - tGov - tYield;

        uint256 rate    = _getRate();
        uint256 rAmount = tAmount    * rate;
        uint256 rGov    = tGov       * rate;
        uint256 rYield  = tYield     * rate;
        uint256 rTransfer = tTransfer * rate;

        // Deduct sender
        if (_isExcluded[from]) { _tOwned[from] -= tAmount;   _rOwned[from] -= rAmount; }
        else                   { _rOwned[from] -= rAmount; }

        // Credit recipient
        if (_isExcluded[to]) { _tOwned[to] += tTransfer; _rOwned[to] += rTransfer; }
        else                 { _rOwned[to] += rTransfer; }

        // Yield: RFI reflection (shrink rTotal)
        if (tYield > 0) {
            _rTotal      -= rYield;
            _tYieldTotal += tYield;
        }

        // Governance: forward to treasury
        if (tGov > 0) {
            if (_isExcluded[treasuryWallet]) {
                _tOwned[treasuryWallet] += tGov;
                _rOwned[treasuryWallet] += rGov;
            } else {
                _rOwned[treasuryWallet] += rGov;
            }
            emit Transfer(from, treasuryWallet, tGov);
        }

        emit Transfer(from, to, tTransfer);
    }

    function _getRate() private view returns (uint256) {
        (uint256 rSupply, uint256 tSupply) = _getCurrentSupply();
        return rSupply / tSupply;
    }

    function _getCurrentSupply() private view returns (uint256, uint256) {
        uint256 rSupply = _rTotal;
        uint256 tSupply = _tTotal;
        for (uint256 i = 0; i < _excluded.length; i++) {
            if (_rOwned[_excluded[i]] > rSupply || _tOwned[_excluded[i]] > tSupply)
                return (_rTotal, _tTotal);
            rSupply -= _rOwned[_excluded[i]];
            tSupply -= _tOwned[_excluded[i]];
        }
        if (rSupply < _rTotal / _tTotal) return (_rTotal, _tTotal);
        return (rSupply, tSupply);
    }

    function _tokenFromReflection(uint256 rAmount) private view returns (uint256) {
        require(rAmount <= _rTotal, "GovernanceYield: amount > rTotal");
        return rAmount / _getRate();
    }
}
